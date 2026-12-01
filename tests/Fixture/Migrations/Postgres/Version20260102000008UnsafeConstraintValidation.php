<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260102000008UnsafeConstraintValidation extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql('ALTER TABLE orders ADD CONSTRAINT fk_orders_user FOREIGN KEY (user_id) REFERENCES users (id) NOT VALID');
        $this->addSql('ALTER TABLE orders VALIDATE CONSTRAINT fk_orders_user');
        $this->addSql('ALTER TABLE users ADD CONSTRAINT chk_email CHECK (email IS NOT NULL) NOT VALID');
        $this->addSql('ALTER TABLE users VALIDATE CONSTRAINT chk_email');
        $this->addSql('ALTER TABLE users DROP CONSTRAINT chk_email');
        $this->addSql('ALTER TABLE users ALTER COLUMN email SET NOT NULL');
        $this->addSql('ALTER TABLE users ADD CONSTRAINT chk_locale CHECK (locale IS NOT NULL) NOT VALID');
        $this->addSql('ALTER TABLE users ALTER COLUMN locale SET NOT NULL');
    }
}
