<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201000015UnsafeRebuildPartitionAndFk extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE users CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $this->addSql('ALTER TABLE users ENGINE=InnoDB, ALGORITHM=INPLACE, LOCK=NONE');
        $this->addSql('ALTER TABLE events DROP PARTITION p2024, ALGORITHM=INPLACE, LOCK=NONE');
        $this->addSql('ALTER TABLE orders ADD CONSTRAINT fk_orders_org FOREIGN KEY (org_id) REFERENCES orgs(id), ALGORITHM=INPLACE, LOCK=NONE');
        $this->addSql('ALTER TABLE users ADD COLUMN nickname VARCHAR(64) DEFAULT NULL, ALGORITHM=INSTANT, LOCK=NONE');
        $this->addSql('ALTER TABLE jobs ADD COLUMN algorithm VARCHAR(50), ADD COLUMN lock INT');
        $this->addSql('CREATE SPATIAL INDEX sp_places_loc ON places (loc)');
    }
}
