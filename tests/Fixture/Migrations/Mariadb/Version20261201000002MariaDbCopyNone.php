<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201000002MariaDbCopyNone extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // MariaDB 11.2+ supports concurrent COPY for eligible operations.
        // This fixture protects against assuming MySQL's COPY behavior for MariaDB.
        $this->addSql('ALTER TABLE users ADD COLUMN nickname VARCHAR(100), ALGORITHM=COPY, LOCK=NONE');
    }

    public function down(Schema $schema): void
    {
    }
}
