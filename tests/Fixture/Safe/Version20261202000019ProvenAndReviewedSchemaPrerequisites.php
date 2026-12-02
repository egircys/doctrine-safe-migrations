<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202000019ProvenAndReviewedSchemaPrerequisites extends AbstractMigration
{
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET SESSION lock_timeout = '2s'");
        $this->addSql('CREATE TABLE fresh_orders (id BIGINT NOT NULL)');
        $this->addSql('CREATE UNIQUE INDEX fresh_orders_id_idx ON fresh_orders (id)');
        $this->addSql('ALTER TABLE fresh_orders ADD CONSTRAINT fresh_orders_pk PRIMARY KEY USING INDEX fresh_orders_id_idx');

        $this->addSql('CREATE TABLE fresh_events (id BIGINT) PARTITION BY RANGE (id)');
        $this->addSql('CREATE INDEX fresh_events_idx ON ONLY fresh_events (id)');
        $this->addSql('CREATE TABLE fresh_events_first (id BIGINT)');
        $this->addSql('ALTER TABLE fresh_events ATTACH PARTITION fresh_events_first FOR VALUES FROM (1) TO (1000)');

        // safe-migrations:ignore pg.create-index-not-concurrent -- Verified existing_events is a partitioned parent; child indexes are built separately.
        $this->addSql('CREATE INDEX existing_events_idx ON ONLY existing_events (id)');
        // safe-migrations:ignore pg.blocking-constraint -- Verified existing_orders_id_idx covers only id, which is already NOT NULL.
        $this->addSql('ALTER TABLE existing_orders ADD CONSTRAINT existing_orders_pk PRIMARY KEY USING INDEX existing_orders_id_idx');
        // safe-migrations:ignore pg.blocking-table-maintenance -- Child and DEFAULT partition have validated CHECK constraints excluding scans.
        $this->addSql('ALTER TABLE existing_events ATTACH PARTITION existing_events_next FOR VALUES FROM (1000) TO (2000)');
    }
}
