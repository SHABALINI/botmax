<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224212926 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Квота и защита от повторной генерации карточек для аккаунта';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!($this->platform instanceof PostgreSQLPlatform), 'Эта миграция требует PostgreSQL.');

        $this->addSql('CREATE TABLE ai_generation (request_id UUID NOT NULL, fingerprint VARCHAR(64) NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, account_id INT NOT NULL, PRIMARY KEY (account_id, request_id))');
        $this->addSql('CREATE INDEX idx_ai_generation_created ON ai_generation (created_at)');
        $this->addSql('CREATE INDEX IDX_B2003E6F9B6B5FBA ON ai_generation (account_id)');
        $this->addSql('ALTER TABLE ai_generation ADD CONSTRAINT FK_B2003E6F9B6B5FBA FOREIGN KEY (account_id) REFERENCES student_account (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!($this->platform instanceof PostgreSQLPlatform), 'Эта миграция требует PostgreSQL.');

        $this->addSql('ALTER TABLE ai_generation DROP CONSTRAINT FK_B2003E6F9B6B5FBA');
        $this->addSql('DROP TABLE ai_generation');
    }
}
