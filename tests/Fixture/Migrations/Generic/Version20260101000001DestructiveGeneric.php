<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260101000001DestructiveGeneric extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("SET lock_timeout = '2s'");
        $this->addSql('DROP TABLE legacy_sessions');
        $this->addSql('ALTER TABLE users DROP COLUMN legacy_flag');
        $this->addSql('RENAME TABLE old_accounts TO accounts');
        $this->addSql('ALTER TABLE accounts RENAME COLUMN full_name TO display_name');
        $this->addSql('TRUNCATE TABLE audit_cache');
        $this->addSql('DELETE FROM stale_tokens');
        $this->addSql('UPDATE users SET active = false');
        // Unbounded DML disguised with WHERE inside subquery / CTE:
        $this->addSql('UPDATE users SET tier = (SELECT name FROM tiers WHERE tiers.id = 1)');
        $this->addSql('WITH expired AS (SELECT id FROM sessions WHERE expired_at < NOW()) DELETE FROM sessions');
        // Safe bounded DML (should NOT trigger):
        $this->addSql("DELETE FROM stale_tokens WHERE expires_at < '2025-01-01'");
        $this->addSql("UPDATE users SET active = true WHERE id = 42");
    }

    public function down(Schema $schema): void
    {
        // down() is intentionally ignored by the linter
        $this->addSql('DROP TABLE should_be_ignored_in_down');
    }
}
