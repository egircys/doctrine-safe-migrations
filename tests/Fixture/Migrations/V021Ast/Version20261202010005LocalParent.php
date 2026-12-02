<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

abstract class ProjectMigration extends AbstractMigration
{
}

final class Version20261202010005LocalParent extends ProjectMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('DROP TABLE orders');
    }
}
