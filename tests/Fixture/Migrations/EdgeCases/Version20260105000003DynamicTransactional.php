<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260105000003DynamicTransactional extends AbstractMigration
{
    private bool $flag = false;

    public function isTransactional(): bool
    {
        return $this->flag;
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET lock_timeout = '2s'");
        $this->addSql('CREATE INDEX CONCURRENTLY idx_orders_created ON orders (created_at)');
    }
}
