<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260102000005PreUpLockTimeoutAndPostUpDdl extends AbstractMigration
{
    public function preUp(Schema $schema): void
    {
        $this->addSql("SET lock_timeout = '3s'");
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE accounts ADD COLUMN timezone VARCHAR(64) NOT NULL DEFAULT 'UTC'");
    }

    public function postUp(Schema $schema): void
    {
        $this->addSql('CREATE INDEX idx_accounts_timezone ON accounts (timezone)');
    }
}
