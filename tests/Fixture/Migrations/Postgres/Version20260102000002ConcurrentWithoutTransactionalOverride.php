<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260102000002ConcurrentWithoutTransactionalOverride extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("SET lock_timeout = '2s'");
        $this->addSql('CREATE INDEX CONCURRENTLY idx_users_email ON users (email)');
    }
}
