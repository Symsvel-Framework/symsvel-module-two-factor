<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Bind external primary authentication to the existing single-use TOTP challenge. */
final class Version20261129110001 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $table = $schema->getTable('symsvel_2fa_challenges');
        $table->addColumn('external_provider', 'string', ['length' => 32, 'notnull' => false]);
        $table->addColumn('external_reference', 'string', ['length' => 64, 'notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        // Dropping proof fields would convert pending external challenges
        // into ordinary password challenges. Refuse that unsafe downgrade.
        $this->throwIrreversibleMigrationException('External primary authentication binding cannot be removed safely.');
    }
}
