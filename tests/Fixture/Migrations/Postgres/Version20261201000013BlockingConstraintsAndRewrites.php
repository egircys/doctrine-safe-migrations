<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201000013BlockingConstraintsAndRewrites extends AbstractMigration
{
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET SESSION lock_timeout = '2s'");
        // Blocking constraints without NOT VALID / USING INDEX:
        $this->addSql('ALTER TABLE users ADD CONSTRAINT chk_age CHECK (age > 0)');
        $this->addSql('ALTER TABLE users ADD CONSTRAINT uq_email UNIQUE (email)');
        $this->addSql('ALTER TABLE bookings ADD CONSTRAINT ex_period EXCLUDE USING gist (period WITH &&)');
        // Table-rewriting ADD COLUMN forms:
        $this->addSql('ALTER TABLE users ADD COLUMN token UUID NOT NULL DEFAULT gen_random_uuid()');
        $this->addSql('ALTER TABLE users ADD COLUMN full_name TEXT GENERATED ALWAYS AS (first_name || last_name) STORED');
        // Blocking maintenance & partition operations:
        $this->addSql('REINDEX TABLE users');
        $this->addSql('VACUUM FULL users');
        $this->addSql('ALTER TABLE events DETACH PARTITION events_2025');
        // Destructive CASCADE:
        $this->addSql('ALTER TABLE users DROP CONSTRAINT fk_org CASCADE');
        // Multi-statement implicit transaction hazards even with isTransactional() => false:
        $this->addSql('ALTER TABLE orders ADD CONSTRAINT chk_total CHECK (total >= 0) NOT VALID; ALTER TABLE orders VALIDATE CONSTRAINT chk_total');
        $this->addSql("SET SESSION lock_timeout = '2s'; CREATE INDEX CONCURRENTLY idx_orders_total ON orders (total)");
    }
}
