<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201000016SafeMysqlMetadataAndDropIndex extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE `users` COMMENT = 'Application users'");
        $this->addSql('ALTER TABLE `users` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $this->addSql('DROP INDEX idx_legacy_email ON `users` ALGORITHM=INPLACE LOCK=NONE');
        $this->addSql("ALTER TABLE `users` ADD COLUMN `status` VARCHAR(32) NOT NULL DEFAULT 'active', ALGORITHM=INSTANT");
    }
}
