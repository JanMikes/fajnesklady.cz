<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261207081903 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE orders ADD renewal_transferred_debt_in_haler INT DEFAULT NULL');
        $this->addSql('ALTER TABLE orders ADD renewal_of_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE orders ADD CONSTRAINT FK_E52FFDEEF52320B4 FOREIGN KEY (renewal_of_id) REFERENCES orders (id) NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_E52FFDEEF52320B4 ON orders (renewal_of_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE orders DROP CONSTRAINT FK_E52FFDEEF52320B4');
        $this->addSql('DROP INDEX IDX_E52FFDEEF52320B4');
        $this->addSql('ALTER TABLE orders DROP renewal_transferred_debt_in_haler');
        $this->addSql('ALTER TABLE orders DROP renewal_of_id');
    }
}
