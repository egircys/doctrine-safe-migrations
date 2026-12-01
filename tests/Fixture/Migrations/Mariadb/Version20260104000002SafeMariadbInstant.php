<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260104000002SafeMariadbInstant extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE `orders` ADD COLUMN `currency` CHAR(3) NOT NULL DEFAULT 'EUR', ALGORITHM=INSTANT");
        $this->addSql('ALTER TABLE `orders` ADD INDEX idx_orders_currency (`currency`), ALGORITHM=NOCOPY, LOCK=NONE');
    }
}
