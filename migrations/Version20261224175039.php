<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224175039 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Дедупликация сообщений вебхука MAX при проверке логина и кода';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!($this->platform instanceof PostgreSQLPlatform), 'Эта миграция требует PostgreSQL.');

        $this->addSql('CREATE TABLE verification_message_receipt (id VARCHAR(64) NOT NULL, reply VARCHAR(32) NOT NULL, received_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_verification_receipt_received ON verification_message_receipt (received_at)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!($this->platform instanceof PostgreSQLPlatform), 'Эта миграция требует PostgreSQL.');

        $this->addSql('DROP TABLE verification_message_receipt');
    }
}
