<?php

declare(strict_types=1);

namespace DoctrineMigrations;

final class BrokenSyntax extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('SELECT 1'
    }
}
