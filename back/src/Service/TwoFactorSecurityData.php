<?php

declare(strict_types=1);

namespace SymSvel\Module\TwoFactor\Service;

use Doctrine\DBAL\Connection;
use SymSvel\Module\Auth\Token\AppPrincipalSecurityContributor;

/** Owns the removal of App TOTP credentials, recovery codes and challenges. */
final readonly class TwoFactorSecurityData implements AppPrincipalSecurityContributor
{
    public function __construct(private Connection $db)
    {
    }

    public function moduleId(): string
    {
        return 'two-factor';
    }

    public function eraseAppPrincipal(int $userId): void
    {
        if ($userId < 1 || !$this->db->isTransactionActive()) {
            throw new \LogicException('App security data removal requires an active identity transaction.');
        }
        foreach (['symsvel_2fa_challenges', 'symsvel_2fa_accounts'] as $table) {
            $this->db->delete($table, ['context' => 'app', 'principal_id' => $userId]);
        }
    }
}
