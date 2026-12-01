<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260102000004SafeNewTableAndNotValidFk extends AbstractMigration
{
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET SESSION lock_timeout = '2s'");
        $this->addSql('CREATE TABLE invoices (id SERIAL NOT NULL, user_id INT NOT NULL, number VARCHAR(64) NOT NULL, PRIMARY KEY(id))');
        // Indexing a brand-new table created in the same migration is exempt:
        $this->addSql('CREATE INDEX idx_invoices_number ON invoices (number)');
        // Autocommit releases the ADD lock before the separate validation statement.
        // The deployment must not wrap this migration in an outer transaction.
        $this->addSql('ALTER TABLE invoices ADD CONSTRAINT fk_invoices_user FOREIGN KEY (user_id) REFERENCES users (id) NOT VALID');
        $this->addSql('ALTER TABLE invoices VALIDATE CONSTRAINT fk_invoices_user');
        // Safe column addition with constant DEFAULT + safe CHECK + SET NOT NULL:
        $this->addSql("ALTER TABLE users ADD COLUMN locale VARCHAR(16) NOT NULL DEFAULT 'en'");
        $this->addSql('ALTER TABLE users ADD CONSTRAINT chk_users_email_not_null CHECK (email IS NOT NULL) NOT VALID');
        $this->addSql('ALTER TABLE users VALIDATE CONSTRAINT chk_users_email_not_null');
        $this->addSql('ALTER TABLE users ALTER COLUMN email SET NOT NULL');
    }
}
