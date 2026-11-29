<?php

declare(strict_types=1);

namespace SymSvel\Module\TwoFactor\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use SymSvel\Module\Auth\Identity\AppFactorConfirmation;
use SymSvel\Module\Auth\Identity\GuardedLoginSecondFactorInterface;
use SymSvel\Module\Auth\Identity\ExternalAppGrant;
use SymSvel\Module\Auth\Identity\ExternalAppProviders;
use SymSvel\Module\Auth\Identity\PrincipalStatus;
use SymSvel\Module\Auth\Identity\TransactionalPrincipalStatus;
use SymSvel\Module\Auth\Identity\SecondFactorChallenge;
use SymSvel\Module\Auth\Identity\SecondFactorVerified;
use SymSvel\Module\Auth\Token\TokenIssuer;
use SymSvel\Module\Auth\Token\TokenSubject;
use SymSvel\Module\Settings\Service\SettingManager;

/**
 * Mandatory second factor for BO; App policy remains configurable.
 * Single-use DBAL challenges never create a separate token system.
 * Full sessions are issued only after factor verification.
 */
final readonly class TwoFactorManager implements GuardedLoginSecondFactorInterface, AppFactorConfirmation
{
    public function __construct(
        private Connection $connection,
        private SettingManager $settings,
        private TotpService $totp,
        private SecretCipher $cipher,
        private RecoveryCodeService $recovery,
        private PrincipalStatus $principals,
        private TokenIssuer $tokens,
        private ?ExternalAppProviders $externalProviders = null,
    ) {
    }

    public function begin(TokenSubject $subject, \DateTimeImmutable $now): ?SecondFactorChallenge
    {
        $result = $this->beginChallenge($subject, $now, null);
        return $result === false ? null : $result;
    }

    public function beginExternal(ExternalAppGrant $grant, \DateTimeImmutable $now): SecondFactorChallenge|false|null
    {
        if ($grant->subject->context !== 'app' || $this->externalProviders === null
            || !$this->principals instanceof TransactionalPrincipalStatus) {
            return false;
        }
        return $this->beginChallenge($grant->subject, $now, $grant);
    }

    private function beginChallenge(TokenSubject $subject, \DateTimeImmutable $now, ?ExternalAppGrant $grant): SecondFactorChallenge|false|null
    {
        $required = $subject->context === 'bo'
            || $this->settings->get('two-factor.app_required') === '1';
        return $this->connection->transactional(function () use ($subject, $now, $required, $grant): SecondFactorChallenge|false|null {
            if ($subject->context === 'app' && $this->principals instanceof TransactionalPrincipalStatus
                && !$this->principals->lockActive($subject)) {
                return $grant === null ? null : false;
            }
            if ($grant !== null && !($this->externalProviders?->allows($grant, $now) ?? false)) {
                return false;
            }
            $account = $this->account($subject);
            if (!$required && (!$account || !(bool) $account['enabled'])) {
                return null;
            }
            if ($account === false) {
                $secret = $this->totp->generateSecret();
                $this->connection->insert('symsvel_2fa_accounts', [
                    'context' => $subject->context,
                    'principal_id' => $subject->id,
                    'secret_ciphertext' => $this->cipher->encrypt($secret),
                    'enabled' => 0,
                    'recovery_hashes' => '[]',
                ]);
            } else {
                $secret = $this->cipher->decrypt((string) $account['secret_ciphertext']);
            }

            $raw = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $expires = $now->modify('+5 minutes');
            $this->connection->insert('symsvel_2fa_challenges', [
                'context' => $subject->context,
                'principal_id' => $subject->id,
                'token_hash' => hash('sha256', $raw),
                'created_at' => self::date($now),
                'expires_at' => self::date($expires),
                'attempts' => 0,
                'external_provider' => $grant?->provider,
                'external_reference' => $grant?->reference,
            ]);

            $needsEnrollment = $account === false || !(bool) $account['enabled'];
            return new SecondFactorChallenge(
                $raw,
                $expires,
                $needsEnrollment,
                $needsEnrollment ? $secret : null,
                $needsEnrollment ? $this->totp->provisioningUri($secret, $subject->context.'-'.$subject->id) : null,
            );
        });
    }

    public function complete(string $context, string $challenge, string $code, \DateTimeImmutable $now): ?SecondFactorVerified
    {
        if (!in_array($context, ['bo', 'app'], true)
            || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $challenge)
            || !preg_match('/^(?:[0-9]{6}|[A-Fa-f0-9]{5}-[A-Fa-f0-9]{5})$/D', $code)) {
            return null;
        }
        $hash = hash('sha256', $challenge);
        $entry = $this->connection->fetchAssociative(
            'SELECT principal_id FROM symsvel_2fa_challenges WHERE token_hash = ? AND context = ?',
            [$hash, $context],
        );
        if ($entry === false) {
            return null;
        }

        $subject = new TokenSubject($context, (int) $entry['principal_id']);
        $codes = [];
        // Auth owns the outer transaction. This is mandatory for the existing
        // SQLite token store, which intentionally rejects nested transactions.
        $issued = $this->tokens->issueWhen($subject, $now,
            function () use ($subject, $context, $hash, $code, $now, &$codes): bool {
                // Lock the native App identity before any challenge/account write.
                $locked = $context === 'app' && $this->principals instanceof TransactionalPrincipalStatus;
                if ($locked && !$this->principals->lockActive($subject)) {
                    return false;
                }
                // Atomic UPDATE acquires the lock before reading account state
                // on all supported databases, including SQLite.
                $affected = $this->connection->executeStatement(
                    'UPDATE symsvel_2fa_challenges SET attempts = attempts + 1
                     WHERE token_hash = ? AND context = ? AND principal_id = ?
                       AND used_at IS NULL AND expires_at > ? AND attempts < 5',
                    [$hash, $context, $subject->id, self::date($now)],
                );
                if ($affected !== 1 || (!$locked && !$this->principals->isActive($subject))) {
                    return false;
                }
                // The successful conditional UPDATE owns the challenge lock.
                // Read its primary proof only now; never trust browser metadata.
                $primary = $this->connection->fetchAssociative(
                    'SELECT external_provider, external_reference FROM symsvel_2fa_challenges WHERE token_hash = ? AND context = ? AND principal_id = ?',
                    [$hash, $context, $subject->id],
                );
                if ($primary === false) return false;
                if ($primary['external_provider'] !== null || $primary['external_reference'] !== null) {
                    $provider = $primary['external_provider'];
                    $reference = $primary['external_reference'];
                    if (!$locked || !is_string($provider) || !preg_match('/^[a-z][a-z0-9-]{0,31}$/D', $provider)
                        || !is_string($reference) || !preg_match('/^[a-f0-9]{64}$/D', $reference)
                        || !($this->externalProviders?->allows(new ExternalAppGrant($provider, $subject, $reference), $now) ?? false)) {
                        // Permanent rejection of this challenge, even if the
                        // external provider is enabled again before expiry.
                        $this->connection->executeStatement(
                            'UPDATE symsvel_2fa_challenges SET used_at = ? WHERE token_hash = ? AND used_at IS NULL',
                            [self::date($now), $hash],
                        );
                        return false;
                    }
                }
                $account = $this->account($subject);
                if ($account === false) {
                    return false;
                }
                if (!$this->verifyFactor($subject, $account, $code, $now, true, $codes)) return false;
                $this->connection->executeStatement(
                    'UPDATE symsvel_2fa_challenges SET used_at = ? WHERE token_hash = ? AND used_at IS NULL',
                    [self::date($now), $hash],
                );
                return true;
            },
        );

        return $issued === null ? null : new SecondFactorVerified($issued, $codes);
    }

    /** Auth owns the outer transaction and has already checked the local password. */
    public function confirmAppFactor(TokenSubject $subject, #[\SensitiveParameter] ?string $code, \DateTimeImmutable $now): bool
    {
        if ($subject->context !== 'app' || !$this->connection->isTransactionActive()
            || !$this->principals instanceof TransactionalPrincipalStatus || !$this->principals->lockActive($subject)) return false;
        try {
            $policy = $this->settings->currentValues(['two-factor.app_required'], true);
        } catch (\DomainException) {
            return false;
        }
        $account = $this->account($subject, true);
        if ($account === false || !(bool) $account['enabled']) {
            // Do not silently bypass a required factor or enroll as part of a profile action.
            return ($policy['two-factor.app_required'] ?? null) !== '1';
        }
        if ($code === null || !preg_match('/^(?:[0-9]{6}|[A-Fa-f0-9]{5}-[A-Fa-f0-9]{5})$/D', $code)) return false;
        $codes = [];
        return $this->verifyFactor($subject, $account, $code, $now, false, $codes);
    }

    /** Share the existing TOTP counter/recovery-code consumption with login. */
    private function verifyFactor(TokenSubject $subject, array $account, #[\SensitiveParameter] string $code, \DateTimeImmutable $now, bool $allowEnrollment, array &$codes): bool
    {
        if (!$allowEnrollment && !(bool) $account['enabled']) return false;
        $secret = $this->cipher->decrypt((string) $account['secret_ciphertext']);
        $counter = $this->totp->matchingCounter($secret, $code, $now->getTimestamp());
        $isEnrollment = !(bool) $account['enabled'];
        if ($counter !== null) {
            if ($account['last_counter'] !== null && $counter <= (int) $account['last_counter']) {
                return false;
            }
            if ($isEnrollment) {
                $generated = $this->recovery->generate();
                $codes = $generated['plain'];
                $this->connection->update('symsvel_2fa_accounts', [
                    'enabled' => 1,
                    'enabled_at' => self::date($now),
                    'last_counter' => $counter,
                    'recovery_hashes' => json_encode($generated['hashed'], JSON_THROW_ON_ERROR),
                ], ['context' => $subject->context, 'principal_id' => $subject->id]);
            } else {
                $this->connection->update('symsvel_2fa_accounts', [
                    'last_counter' => $counter,
                ], ['context' => $subject->context, 'principal_id' => $subject->id]);
            }
        } else {
            if ($isEnrollment) {
                return false;
            }
            $hashes = json_decode((string) $account['recovery_hashes'], true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($hashes)) {
                throw new \RuntimeException('Corrupt 2FA recovery-code data.');
            }
            $remaining = $this->recovery->consume($code, $hashes);
            if ($remaining === null) {
                return false;
            }
            $this->connection->update('symsvel_2fa_accounts', [
                'recovery_hashes' => json_encode($remaining, JSON_THROW_ON_ERROR),
            ], ['context' => $subject->context, 'principal_id' => $subject->id]);
        }
        return true;
    }

    /** @return array<string, mixed>|false */
    private function account(TokenSubject $subject, bool $lock = false): array|false
    {
        $sql = 'SELECT secret_ciphertext, enabled, last_counter, recovery_hashes
             FROM symsvel_2fa_accounts WHERE context = ? AND principal_id = ?';
        if ($lock) {
            if (!$this->connection->isTransactionActive()) throw new \LogicException('Factor lock requires a transaction.');
            if (!$this->connection->getDatabasePlatform() instanceof SQLitePlatform) $sql .= ' FOR UPDATE';
        }
        return $this->connection->fetchAssociative($sql, [$subject->context, $subject->id]);
    }

    private static function date(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
