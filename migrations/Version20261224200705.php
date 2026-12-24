<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224200705 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Состояние интервального повторения карточек';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!($this->platform instanceof PostgreSQLPlatform), 'Эта миграция требует PostgreSQL.');

        $this->addSql('ALTER TABLE card ADD due_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE card ADD review_count INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE card ADD review_interval_days INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE card ADD last_rating VARCHAR(5) DEFAULT NULL');
        $this->addSql(<<<'SQL'
            ALTER TABLE card ADD CONSTRAINT chk_card_review CHECK (
                review_interval_days BETWEEN 0 AND 365
                AND review_count >= 0
                AND ((review_count = 0 AND due_at IS NULL AND last_rating IS NULL AND review_interval_days = 0)
                    OR (review_count > 0 AND due_at IS NOT NULL AND last_rating IS NOT NULL
                        AND last_rating IN ('again', 'hard', 'good', 'easy')
                        AND ((last_rating = 'again') = (review_interval_days = 0))))
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!($this->platform instanceof PostgreSQLPlatform), 'Эта миграция требует PostgreSQL.');

        $this->addSql('ALTER TABLE card DROP CONSTRAINT chk_card_review');
        $this->addSql('ALTER TABLE card DROP due_at');
        $this->addSql('ALTER TABLE card DROP review_count');
        $this->addSql('ALTER TABLE card DROP review_interval_days');
        $this->addSql('ALTER TABLE card DROP last_rating');
    }
}
