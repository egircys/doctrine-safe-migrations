<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202000018UnprovenSchemaExemptions extends AbstractMigration
{
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET SESSION lock_timeout = '2s'");

        // ONLY also accepts ordinary tables; the relation type is unknown here.
        $this->addSql('CREATE INDEX idx_orders_id ON ONLY orders (id)');

        // An existing UNIQUE index does not establish that its columns are NOT NULL.
        $this->addSql('ALTER TABLE orders ADD CONSTRAINT orders_pk PRIMARY KEY USING INDEX orders_id_unique');

        // An existing DEFAULT partition can require scanning even for an empty child.
        $this->addSql('CREATE TABLE events_2027 (id BIGINT, created_at DATE)');
        $this->addSql("ALTER TABLE events ATTACH PARTITION events_2027 FOR VALUES FROM ('2027-01-01') TO ('2028-01-01')");
    }
}
