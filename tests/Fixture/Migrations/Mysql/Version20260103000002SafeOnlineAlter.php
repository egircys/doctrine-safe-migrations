<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260103000002SafeOnlineAlter extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql(
            'CREATE TABLE `audit_logs` (`id` INT AUTO_INCREMENT NOT NULL, `event_key` VARCHAR(64) NOT NULL, PRIMARY KEY(`id`)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
        );
        // Unique index on brand-new table created in this migration is safe:
        $this->addSql('CREATE UNIQUE INDEX uniq_audit_event_key ON `audit_logs` (`event_key`)');
        // Instant column addition with DEFAULT (ALGORITHM=INSTANT alone is valid MySQL 8+):
        $this->addSql("ALTER TABLE `users` ADD COLUMN `nickname` VARCHAR(100) NOT NULL DEFAULT '', ALGORITHM=INSTANT");
        // Explicit INPLACE + LOCK=NONE for index on existing table:
        $this->addSql('ALTER TABLE `users` ADD INDEX idx_users_created (`created_at`), ALGORITHM=INPLACE, LOCK=NONE');
    }
}
