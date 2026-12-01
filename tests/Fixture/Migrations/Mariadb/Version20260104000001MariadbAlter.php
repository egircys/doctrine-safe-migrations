<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260104000001MariadbAlter extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            # MariaDB hash comment should be stripped cleanly
            ALTER TABLE `orders`
                ADD COLUMN `reference` VARCHAR(32) NOT NULL,
                ALGORITHM=NOCOPY
        SQL);
    }
}
