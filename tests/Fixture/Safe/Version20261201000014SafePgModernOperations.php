<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201000014SafePgModernOperations extends AbstractMigration
{
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET SESSION lock_timeout = '2s'");
        $this->addSql('REINDEX INDEX CONCURRENTLY idx_users_email');
        $this->addSql('REFRESH MATERIALIZED VIEW CONCURRENTLY mv_daily_stats');
        $this->addSql('ALTER TABLE events DETACH PARTITION events_2024 CONCURRENTLY');
        $this->addSql('ALTER TABLE users ADD CONSTRAINT uq_users_email UNIQUE USING INDEX idx_users_email');
        $this->addSql('ALTER TABLE users ADD COLUMN created_at TIMESTAMPTZ NOT NULL DEFAULT now()');
        $this->addSql('ALTER TABLE users ADD COLUMN display_total INT GENERATED ALWAYS AS (subtotal + tax) VIRTUAL');
        $this->addSql('CREATE TABLE fresh_events (id BIGINT NOT NULL) PARTITION BY RANGE (id)');
        $this->addSql('CREATE TABLE events_2027 (id BIGINT NOT NULL)');
        $this->addSql('ALTER TABLE fresh_events ATTACH PARTITION events_2027 FOR VALUES FROM (2027) TO (2028)');
        $this->addSql('DELETE FROM expired_tokens WHERE 1 = 1 AND id = 42');
    }
}
