<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260102000003SafeConcurrentIndex extends AbstractMigration
{
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET lock_timeout = '2s'");
        $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_users_email ON users (email)');
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS idx_users_old_email');
    }
}
