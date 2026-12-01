<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260102000007SafeBoundedDataMigration extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Bounded DML data migration with explicit WHERE clauses';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE users SET plan = 'pro' WHERE id BETWEEN 1 AND 1000 AND plan = 'legacy_pro'");
        $this->addSql("DELETE FROM expired_sessions WHERE expires_at < '2025-01-01'");
    }
}
