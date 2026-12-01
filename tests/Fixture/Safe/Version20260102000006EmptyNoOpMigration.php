<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260102000006EmptyNoOpMigration extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Empty no-op migration should produce zero findings';
    }

    public function up(Schema $schema): void
    {
        // Intentionally empty
    }
}
