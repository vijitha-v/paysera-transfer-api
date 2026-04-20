<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20260420103337 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE accounts (id BINARY(16) NOT NULL, owner_name VARCHAR(255) NOT NULL, balance_minor BIGINT DEFAULT 0 NOT NULL, currency VARCHAR(3) NOT NULL, version INT DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB');
        $this->addSql('CREATE TABLE transfers (id BINARY(16) NOT NULL, source_account_id BINARY(16) NOT NULL, destination_account_id BINARY(16) NOT NULL, amount_minor BIGINT NOT NULL, currency VARCHAR(3) NOT NULL, status VARCHAR(16) NOT NULL, idempotency_key VARCHAR(255) NOT NULL, failure_reason VARCHAR(255) DEFAULT NULL, created_at DATETIME NOT NULL, completed_at DATETIME DEFAULT NULL, INDEX idx_transfers_source (source_account_id), INDEX idx_transfers_destination (destination_account_id), INDEX idx_transfers_created_at (created_at), UNIQUE INDEX uniq_transfers_idempotency_key (idempotency_key), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP TABLE accounts');
        $this->addSql('DROP TABLE transfers');
    }
}
