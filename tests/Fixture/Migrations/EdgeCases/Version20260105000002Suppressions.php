<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260105000002Suppressions extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("SET lock_timeout = '2s'");

        // Valid trailing inline suppression:
        $this->addSql('DROP TABLE legacy_archive'); // safe-migrations:ignore generic.drop-table -- Removed in v2.4, zero traffic

        // Valid ignore-next-line suppression:
        // safe-migrations:ignore-next-line generic.drop-column -- Entity mapping removed two releases ago
        $this->addSql('ALTER TABLE users DROP COLUMN old_bio');

        // Valid stacked suppressions on a multi-action statement:
        // safe-migrations:ignore-next-line pg.alter-column-type -- Metadata-only VARCHAR widening verified on PG 16
        // safe-migrations:ignore-next-line generic.rename-table-or-column -- Internal scratch table with zero external readers
        $this->addSql('ALTER TABLE scratch ALTER COLUMN code TYPE VARCHAR(255), RENAME COLUMN a TO b');

        // Valid suppression for audited dynamic SQL:
        $sql = 'SELECT 1';
        // safe-migrations:ignore analysis.unanalyzed-sql -- Static allowlist verified in code review
        $this->addSql($sql);
        // An audited unknown statement does not prove that earlier session settings remain in force.
        $this->addSql("SET SESSION lock_timeout = '2s'");

        // INVALID bare suppression (missing -- reason): must NOT suppress!
        // safe-migrations:ignore generic.truncate-table
        $this->addSql('TRUNCATE TABLE temp_events');

        // INVALID empty reason: must NOT suppress!
        // safe-migrations:ignore-next-line generic.drop-table --   
        $this->addSql('DROP TABLE still_flagged');

        // INVALID unknown rule ID:
        // safe-migrations:ignore pg.nonexistent-rule -- Typo in rule name
        $this->addSql("ALTER TABLE users ADD COLUMN safe_col VARCHAR(32) DEFAULT 'ok'");
    }
}
