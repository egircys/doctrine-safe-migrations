<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260102000009UnsafeContextProofs extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql('CREATE TABLE IF NOT EXISTS users (id INT NOT NULL)');
        $this->addSql('CREATE INDEX idx_users_id ON users (id)');
        $this->addSql('CREATE TABLE "Accounts" (id INT NOT NULL)');
        $this->addSql('CREATE INDEX idx_accounts_id ON accounts (id)');
        if (!$schema->hasTable('profiles')) {
            $this->addSql('CREATE TABLE profiles (id INT NOT NULL)');
        }
        $this->addSql('CREATE INDEX idx_profiles_id ON profiles (id)');
        $this->addSql('CREATE TABLE seed_statuses (id INT NOT NULL)');
        $this->addSql('INSERT INTO seed_statuses (id) VALUES (1)');
        $this->addSql('ALTER TABLE seed_statuses ADD COLUMN label TEXT NOT NULL');
        $this->addSql('RESET lock_timeout');
        $this->addSql('ALTER TABLE users ADD COLUMN bio TEXT');
    }
}
