<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260102000012SameStatementCheckValidation extends AbstractMigration
{
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET SESSION lock_timeout = '2s'");
        $this->addSql('ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL) NOT VALID');
        // The ADD committed, but this combined command scans under SET NOT NULL's stronger lock.
        $this->addSql('ALTER TABLE users VALIDATE CONSTRAINT chk_email, ALTER COLUMN email SET NOT NULL');
    }
}
