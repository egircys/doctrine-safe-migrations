<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260102000011SafeExistingConstraintValidation extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        // The ADD committed in a previous deployment, so its stronger lock is gone.
        $this->addSql('ALTER TABLE orders VALIDATE CONSTRAINT fk_orders_user');

        // Seeded tables are still new; normal index creation remains appropriate.
        $this->addSql('CREATE TABLE "TenantEvents" (id INT NOT NULL, label TEXT NOT NULL)');
        $this->addSql("INSERT INTO \"TenantEvents\" (id, label) VALUES (1, 'created')");
        $this->addSql('CREATE INDEX idx_tenant_events_label ON "TenantEvents" (label)');
    }
}
