<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202000022SafeNewTableAndBoundedCleanup extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE parent (id INT PRIMARY KEY)');
        $this->addSql('CREATE TABLE child (id INT PRIMARY KEY, parent_id INT)');
        $this->addSql('ALTER TABLE child ADD COLUMN email VARCHAR(100), ALGORITHM=INSTANT');
        $this->addSql('ALTER TABLE child ADD FOREIGN KEY (parent_id) REFERENCES parent (id), ALGORITHM=COPY, LOCK=SHARED');

        $this->addSql('DELETE FROM audit_logs ORDER BY id LIMIT 1000');
        $this->addSql('DELETE FROM audit_logs WHERE TRUE ORDER BY id LIMIT 1000');
        $this->addSql('UPDATE users SET active = 0 ORDER BY id LIMIT 1000');
        $this->addSql('DELETE FROM users WHERE 9007199254740992 = 9007199254740993');
    }
}
