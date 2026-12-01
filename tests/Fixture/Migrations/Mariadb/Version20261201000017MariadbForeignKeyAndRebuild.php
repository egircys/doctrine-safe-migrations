<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201000017MariadbForeignKeyAndRebuild extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // MariaDB COPY + LOCK=NONE for ADD FOREIGN KEY is version-dependent (11.2+ online),
        // while explicit ALGORITHM=NOCOPY fails under default foreign_key_checks=ON:
        $this->addSql('ALTER TABLE orders ADD CONSTRAINT fk_orders_org FOREIGN KEY (org_id) REFERENCES orgs(id), ALGORITHM=NOCOPY, LOCK=NONE');
        $this->addSql('ALTER TABLE events TRUNCATE PARTITION p2024, ALGORITHM=INPLACE, LOCK=NONE');
    }
}
