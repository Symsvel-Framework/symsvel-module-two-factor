<?php

declare(strict_types=1);

namespace SymSvel\Module\TwoFactor\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Auth\Identity\TransactionalPrincipalStatus;
use SymSvel\Module\Auth\Identity\ExternalAppGrant;
use SymSvel\Module\Auth\Identity\ExternalAppIdentityProvider;
use SymSvel\Module\Auth\Identity\ExternalAppProviders;
use SymSvel\Module\TwoFactor\Service\TwoFactorSecurityData;
use SymSvel\Module\Auth\Token\DbalTokenStore;
use SymSvel\Module\Auth\Token\TokenFactory;
use SymSvel\Module\Auth\Token\TokenIssuer;
use SymSvel\Module\Auth\Token\TokenSubject;
use SymSvel\Module\Settings\Entity\Setting;
use SymSvel\Module\Settings\Repository\SettingRepository;
use SymSvel\Module\Settings\Service\SettingKeyQualifier;
use SymSvel\Module\Settings\Service\SettingManager;
use SymSvel\Module\Settings\Service\SettingRegistry;
use SymSvel\Module\Settings\Service\SettingSecretCipher;
use SymSvel\Module\TwoFactor\Service\RecoveryCodeService;
use SymSvel\Module\TwoFactor\Service\SecretCipher;
use SymSvel\Module\TwoFactor\Service\TotpService;
use SymSvel\Module\TwoFactor\Service\TwoFactorManager;
use SymSvel\Module\TwoFactor\Service\TwoFactorSettingDefinitionProvider;

/** Real DBAL + real Auth token issuer: no mock shortcuts around transaction semantics. */
final class TwoFactorManagerTest extends TestCase
{
    private function services(bool $withExternalProvider = false): array
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite required for 2FA integration.');
        }
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach ([
            'CREATE TABLE symsvel_2fa_accounts (id INTEGER PRIMARY KEY AUTOINCREMENT, context VARCHAR(8) NOT NULL, principal_id INTEGER NOT NULL, secret_ciphertext TEXT NOT NULL, enabled INTEGER NOT NULL DEFAULT 0, enabled_at TEXT, last_counter BIGINT, recovery_hashes TEXT NOT NULL, UNIQUE(context, principal_id))',
            'CREATE TABLE symsvel_2fa_challenges (id INTEGER PRIMARY KEY AUTOINCREMENT, context VARCHAR(8) NOT NULL, principal_id INTEGER NOT NULL, token_hash VARCHAR(64) UNIQUE NOT NULL, expires_at TEXT NOT NULL, created_at TEXT NOT NULL, used_at TEXT, attempts INTEGER NOT NULL DEFAULT 0, external_provider VARCHAR(32), external_reference VARCHAR(64))',
            'CREATE TABLE symsvel_auth_access_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, context VARCHAR(8) NOT NULL, principal_id INTEGER NOT NULL, family_id VARCHAR(32) NOT NULL, token_hash VARCHAR(64) UNIQUE NOT NULL, expires_at TEXT NOT NULL, created_at TEXT NOT NULL, revoked_at TEXT)',
            'CREATE TABLE symsvel_auth_refresh_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, context VARCHAR(8) NOT NULL, principal_id INTEGER NOT NULL, family_id VARCHAR(32) NOT NULL, token_hash VARCHAR(64) UNIQUE NOT NULL, expires_at TEXT NOT NULL, created_at TEXT NOT NULL, revoked_at TEXT, used_at TEXT)',
        ] as $sql) {
            $connection->executeStatement($sql);
        }

        $config = ORMSetup::createAttributeMetadataConfiguration(
            paths: [dirname((new \ReflectionClass(Setting::class))->getFileName())],
            isDevMode: true,
        );
        $config->enableNativeLazyObjects(true);
        $em = new EntityManager($connection, $config);
        (new SchemaTool($em))->createSchema([$em->getClassMetadata(Setting::class)]);
        $doctrine = $this->createMock(ManagerRegistry::class);
        $doctrine->method('getManagerForClass')->willReturn($em);
        $registry = new SettingRegistry([]);
        $registry->registerOwned(new TwoFactorSettingDefinitionProvider(), 'two-factor', new SettingKeyQualifier());
        $settings = new SettingManager($registry, new SettingRepository($doctrine), $em,
            new SettingSecretCipher('test-settings-crypto'));
        $status = new class($connection) implements TransactionalPrincipalStatus {
            public bool $active = true;
            public int $locks = 0;
            public function __construct(private Connection $db) {}
            public function isActive(TokenSubject $subject): bool { return $this->active; }
            public function lockActive(TokenSubject $subject): bool
            {
                if (!$this->db->isTransactionActive()) throw new \LogicException('No transaction.');
                ++$this->locks;
                return $this->active;
            }
        };
        $provider = new class($connection, $status) implements ExternalAppIdentityProvider {
            public bool $allowed = true;
            public int $checks = 0;
            public function __construct(private Connection $db, private object $status) {}
            public function providerId(): string { return 'fixture'; }
            public function redeem(string $code, string $state, string $browserProof, \DateTimeImmutable $now): ?ExternalAppGrant
            { return null; }
            public function allows(TokenSubject $subject, string $reference, \DateTimeImmutable $now): bool
            {
                if (!$this->db->isTransactionActive() || $this->status->locks < 1) throw new \LogicException('Missing owner lock.');
                ++$this->checks;
                return $this->allowed && $subject->context === 'app' && $reference === str_repeat('a', 64);
            }
        };
        $manager = new TwoFactorManager(
            $connection, $settings, new TotpService(), new SecretCipher('test-totp-crypto'),
            new RecoveryCodeService(), $status, new TokenIssuer(new DbalTokenStore($connection), new TokenFactory()),
            new ExternalAppProviders($withExternalProvider ? [$provider] : []),
        );
        return [$connection, $settings, $manager, $status, $em, $provider];
    }

    private static function otp(string $base32, int $timestamp): string
    {
        $bits = '';
        foreach (str_split($base32) as $char) {
            $bits .= str_pad(decbin((int) strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567', $char)), 5, '0', STR_PAD_LEFT);
        }
        $key = '';
        foreach (str_split($bits, 8) as $chunk) {
            if (strlen($chunk) === 8) $key .= chr(bindec($chunk));
        }
        $step = intdiv($timestamp, 30);
        $hash = hash_hmac('sha1', pack('N2', ($step >> 32) & 0xFFFFFFFF, $step & 0xFFFFFFFF), $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $binary = ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF);
        return str_pad((string) ($binary % 1000000), 6, '0', STR_PAD_LEFT);
    }

    public function testRequiredBoEnrollmentCannotIssueTokensBeforeValidCode(): void
    {
        [$connection, $settings, $manager, , $em] = $this->services();
        try {
            $now = new \DateTimeImmutable('@1111111109');
            $subject = new TokenSubject('bo', 7);
            $challenge = $manager->begin($subject, $now);
            self::assertNotNull($challenge);
            self::assertTrue($challenge->enrollmentRequired);
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM symsvel_auth_access_tokens'));
            self::assertNotSame($challenge->totpSecret,
                $connection->fetchOne('SELECT secret_ciphertext FROM symsvel_2fa_accounts'));
            self::assertNull($manager->complete('bo', $challenge->challenge, '111111', $now));
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM symsvel_auth_access_tokens'));

            $code = self::otp((string) $challenge->totpSecret, $now->getTimestamp());
            $result = $manager->complete('bo', $challenge->challenge, $code, $now);
            self::assertNotNull($result);
            self::assertSame('bo', $result->tokens->context);
            self::assertCount(8, $result->recoveryCodes);
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM symsvel_auth_access_tokens'));
            self::assertNull($manager->complete('bo', $challenge->challenge, $code, $now));

            $next = $manager->begin($subject, $now);
            self::assertFalse($next->enrollmentRequired);
            self::assertNull($manager->complete('bo', $next->challenge, $code, $now)); // Anti-replay.
            $later = $now->modify('+30 seconds');
            $valid = self::otp((string) $challenge->totpSecret, $later->getTimestamp());
            self::assertNotNull($manager->complete('bo', $next->challenge, $valid, $later));
        } finally {
            $em->getConnection()->close();
        }
    }

    public function testContextsIndependentAndRecoveryCodeIsSingleUse(): void
    {
        [$connection, $settings, $manager, , $em] = $this->services();
        try {
            $settings->set('two-factor.app_required', '1');
            $settings->flush();
            $time = new \DateTimeImmutable('@1111111109');
            $boChallenge = $manager->begin(new TokenSubject('bo', 7), $time);
            self::assertNotNull($boChallenge);
            self::assertTrue($boChallenge->enrollmentRequired);
            $subject = new TokenSubject('app', 7);
            $challenge = $manager->begin($subject, $time);
            self::assertNotNull($challenge);
            self::assertNull($manager->complete('bo', $challenge->challenge, '123456', $time));
            $result = $manager->complete('app', $challenge->challenge,
                self::otp((string) $challenge->totpSecret, $time->getTimestamp()), $time);
            self::assertNotNull($result);
            $recovery = $result->recoveryCodes[0];
            $second = $manager->begin($subject, $time->modify('+30 seconds'));
            self::assertNotNull($manager->complete('app', $second->challenge, $recovery, $time->modify('+30 seconds')));
            $third = $manager->begin($subject, $time->modify('+60 seconds'));
            self::assertNull($manager->complete('app', $third->challenge, $recovery, $time->modify('+60 seconds')));
            self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM symsvel_auth_access_tokens'));
        } finally {
            $em->getConnection()->close();
        }
    }

    public function testExpiredChallengeAndDisabledPrincipalFailClosed(): void
    {
        [$connection, $settings, $manager, $status, $em] = $this->services();
        try {
            $time = new \DateTimeImmutable('@1111111109');
            $challenge = $manager->begin(new TokenSubject('bo', 11), $time);
            $code = self::otp((string) $challenge->totpSecret, $time->getTimestamp());
            self::assertNull($manager->complete('bo', $challenge->challenge, $code, $time->modify('+6 minutes')));
            $status->active = false;
            self::assertNull($manager->complete('bo', $challenge->challenge, $code, $time));
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM symsvel_auth_access_tokens'));
        } finally {
            $em->getConnection()->close();
        }
    }

    public function testFiveFailedAttemptsExhaustOnlyThatChallenge(): void
    {
        [$connection, $settings, $manager, , $em] = $this->services();
        try {

            $now = new \DateTimeImmutable('@1111111109');
            $subject = new TokenSubject('bo', 27);
            $challenge = $manager->begin($subject, $now);
            self::assertNotNull($challenge);

            // A recovery code cannot enroll a new account; each submission
            // nevertheless consumes one of the challenge's five attempts.
            for ($i = 0; $i < 5; ++$i) {
                self::assertNull($manager->complete('bo', $challenge->challenge, 'AAAAA-AAAAA', $now));
            }

            self::assertSame(5, (int) $connection->fetchOne(
                'SELECT attempts FROM symsvel_2fa_challenges WHERE token_hash = ?',
                [hash('sha256', $challenge->challenge)],
            ));

            $valid = self::otp((string) $challenge->totpSecret, $now->getTimestamp());
            self::assertNull($manager->complete('bo', $challenge->challenge, $valid, $now));
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM symsvel_auth_access_tokens'));

            $next = $manager->begin($subject, $now);
            self::assertNotNull($next);
            self::assertNotSame($challenge->challenge, $next->challenge);
            self::assertNotNull($manager->complete('bo', $next->challenge, $valid, $now));
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM symsvel_auth_access_tokens'));
        } finally {
            $em->getConnection()->close();
        }
    }
    public function testBoAlwaysRequiresSecondFactorAndAppRemainsOptIn(): void
    {
        [$connection, $settings, $manager, , $em] = $this->services();
        try {
            $now = new \DateTimeImmutable('@1111111109');
            $subject = new TokenSubject('bo', 31);

            // Even when no Settings value is present, BO must enroll first.
            $bo = $manager->begin($subject, $now);
            self::assertNotNull($bo);
            self::assertTrue($bo->enrollmentRequired);
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM symsvel_auth_access_tokens'));

            // App remains password-only unless its own policy is enabled or
            // the account has previously enrolled in 2FA.
            self::assertNull($manager->begin(new TokenSubject('app', 31), $now));
        } finally {
            $em->getConnection()->close();
        }
    }

    public function testAppRetentionGuardAndSecurityDataRemovalAreScopedAndTransactional(): void
    {
        [$db, $settings, $manager, $status, $em] = $this->services();
        try {
            $settings->set('two-factor.app_required', '1');
            $settings->flush();
            $now = new \DateTimeImmutable('@1111111109');
            $subject = new TokenSubject('app', 7);
            $status->active = false;
            self::assertNull($manager->begin($subject, $now));
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_2fa_accounts'));
            $status->active = true;
            $challenge = $manager->begin($subject, $now);
            self::assertNotNull($challenge);
            $manager->begin(new TokenSubject('bo', 7), $now);
            $manager->begin(new TokenSubject('app', 8), $now);
            $status->active = false;
            self::assertNull($manager->complete('app', $challenge->challenge, self::otp((string) $challenge->totpSecret, $now->getTimestamp()), $now));
            self::assertGreaterThanOrEqual(3, $status->locks);
            $owner = new TwoFactorSecurityData($db);
            try {
                $owner->eraseAppPrincipal(7);
                self::fail('Removal without a transaction accepted.');
            } catch (\LogicException) {
            }
            $db->beginTransaction();
            $owner->eraseAppPrincipal(7);
            $db->rollBack();
            self::assertSame(3, (int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_2fa_accounts'));
            $db->transactional(static fn () => $owner->eraseAppPrincipal(7));
            foreach (['symsvel_2fa_accounts', 'symsvel_2fa_challenges'] as $table) {
                self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM '.$table));
                self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM '.$table.' WHERE context = ? AND principal_id = ?', ['app', 7]));
            }
        } finally {
            $em->getConnection()->close();
        }
    }

    public function testExternalChallengeRevalidatesGrantAndNeverDowngradesToPassword(): void
    {
        [$db, $settings, $manager, $status, $em, $provider] = $this->services(true);
        try {
            $now = new \DateTimeImmutable('@1111111109');
            $subject = new TokenSubject('app', 7);
            $grant = new ExternalAppGrant('fixture', $subject, str_repeat('a', 64));
            self::assertFalse($manager->beginExternal(new ExternalAppGrant('fixture', new TokenSubject('bo', 7), str_repeat('a', 64)), $now));
            self::assertFalse($manager->beginExternal(new ExternalAppGrant('unknown', $subject, str_repeat('a', 64)), $now));
            $status->active = false;
            self::assertFalse($manager->beginExternal($grant, $now));
            $status->active = true;
            $provider->allowed = false;
            self::assertFalse($manager->beginExternal($grant, $now));
            $provider->allowed = true;
            self::assertNull($manager->beginExternal($grant, $now)); // Valid but no 2FA required.
            $settings->set('two-factor.app_required', '1');
            $settings->flush();
            $challenge = $manager->beginExternal($grant, $now);
            self::assertInstanceOf(\SymSvel\Module\Auth\Identity\SecondFactorChallenge::class, $challenge);
            $row = $db->fetchAssociative('SELECT external_provider, external_reference FROM symsvel_2fa_challenges WHERE token_hash = ?', [hash('sha256', $challenge->challenge)]);
            self::assertSame('fixture', $row['external_provider']);
            self::assertSame(str_repeat('a', 64), $row['external_reference']);
            $code = self::otp((string) $challenge->totpSecret, $now->getTimestamp());
            $provider->allowed = false;
            self::assertNull($manager->complete('app', $challenge->challenge, $code, $now));
            $provider->allowed = true;
            self::assertNull($manager->complete('app', $challenge->challenge, $code, $now));
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_auth_access_tokens'));
            self::assertSame(0, (int) $db->fetchOne('SELECT enabled FROM symsvel_2fa_accounts'));
            $next = $manager->beginExternal($grant, $now);
            self::assertInstanceOf(\SymSvel\Module\Auth\Identity\SecondFactorChallenge::class, $next);
            self::assertNotNull($manager->complete('app', $next->challenge, $code, $now));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_auth_access_tokens'));
            $later = $now->modify('+30 seconds');
            $ordinary = $manager->begin($subject, $later);
            $provider->allowed = false;
            self::assertNotNull($manager->complete('app', $ordinary->challenge, self::otp((string) $challenge->totpSecret, $later->getTimestamp()), $later));
            self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_auth_access_tokens'));
            self::assertGreaterThan(3, $provider->checks);
        } finally {
            $em->getConnection()->close();
        }
    }

    public function testMissingOrMalformedPrimaryBindingCannotIssueTokens(): void
    {
        [$db, $settings, $manager, , $em] = $this->services();
        try {
            $settings->set('two-factor.app_required', '1');
            $settings->flush();
            $now = new \DateTimeImmutable('@1111111109');
            $subject = new TokenSubject('app', 7);
            foreach ([
                ['external_provider' => 'removed', 'external_reference' => str_repeat('a', 64)],
                ['external_provider' => 'fixture', 'external_reference' => null],
                ['external_provider' => null, 'external_reference' => str_repeat('a', 64)],
            ] as $binding) {
                $challenge = $manager->begin($subject, $now);
                $db->update('symsvel_2fa_challenges', $binding, ['token_hash' => hash('sha256', $challenge->challenge)]);
                self::assertNull($manager->complete('app', $challenge->challenge, self::otp((string) $challenge->totpSecret, $now->getTimestamp()), $now));
            }
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_auth_access_tokens'));
        } finally {
            $em->getConnection()->close();
        }
    }

    public function testSensitiveActionConsumesNativeFactorWithoutIssuingSessionOrEnrolling(): void
    {
        [$db, $settings, $manager, $status, $em] = $this->services();
        try {
            $subject = new TokenSubject('app', 7);
            $now = new \DateTimeImmutable('@1111111109');
            $confirm = static fn (?string $code, \DateTimeImmutable $at): bool =>
                $db->transactional(static fn (): bool => $manager->confirmAppFactor($subject, $code, $at));
            self::assertFalse($manager->confirmAppFactor($subject, null, $now));
            self::assertFalse($confirm(null, $now), 'Unsynchronized policy fails closed.');
            $settings->set('two-factor.app_required', '0');
            $settings->flush();
            self::assertTrue($confirm(null, $now));
            $settings->set('two-factor.app_required', '1');
            $settings->flush();
            self::assertFalse($confirm(null, $now));
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_2fa_accounts'));
            $challenge = $manager->begin($subject, $now);
            self::assertNotNull($challenge);
            $secret = (string) $challenge->totpSecret;
            self::assertFalse($confirm(self::otp($secret, $now->getTimestamp()), $now));
            $enrolled = $manager->complete('app', $challenge->challenge, self::otp($secret, $now->getTimestamp()), $now);
            self::assertNotNull($enrolled);
            $settings->set('two-factor.app_required', '0');
            $settings->flush();
            $later = $now->modify('+30 seconds');
            self::assertFalse($confirm(null, $later), 'An enrolled account always needs its factor.');
            $code = self::otp($secret, $later->getTimestamp());
            self::assertTrue($confirm($code, $later));
            self::assertFalse($confirm($code, $later), 'No replay across sensitive actions.');
            $next = $manager->begin($subject, $later);
            self::assertNull($manager->complete('app', $next->challenge, $code, $later), 'No replay into login.');
            $recovery = $enrolled->recoveryCodes[0];
            self::assertTrue($confirm($recovery, $later));
            self::assertFalse($confirm($recovery, $later));
            self::assertNull($manager->complete('app', $next->challenge, $recovery, $later));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_auth_access_tokens'));
            self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM symsvel_2fa_challenges'));
            $status->active = false;
            self::assertFalse($confirm(self::otp($secret, $now->modify('+60 seconds')->getTimestamp()), $now->modify('+60 seconds')));
            self::assertFalse($db->transactional(static fn () => $manager->confirmAppFactor(new TokenSubject('bo', 7), null, $now)));
        } finally {
            $em->getConnection()->close();
        }
    }
}
