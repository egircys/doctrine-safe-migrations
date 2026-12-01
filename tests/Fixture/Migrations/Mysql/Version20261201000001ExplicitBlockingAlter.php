<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201000001ExplicitBlockingAlter extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE users ADD COLUMN nickname VARCHAR(100), ALGORITHM=COPY, LOCK=EXCLUSIVE');
        $this->addSql('ALTER TABLE users ADD COLUMN bio TEXT, ALGORITHM=INPLACE, LOCK=SHARED');
        $this->addSql('ALTER TABLE users ADD COLUMN timezone VARCHAR(64), ALGORITHM=COPY, LOCK=DEFAULT');
    }

    public function down(Schema $schema): void
    {
    }
}
