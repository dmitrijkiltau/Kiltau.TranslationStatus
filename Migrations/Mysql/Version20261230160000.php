<?php

declare(strict_types=1);

namespace Neos\Flow\Persistence\Doctrine\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Translations editors marked as up to date. Not a table of the projection: a replay would empty it.
 */
final class Version20261230160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the table for confirmed translations of Kiltau.TranslationStatus';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Migration can only be executed on MySQL or MariaDB.');

        $this->addSql(<<<'SQL'
            CREATE TABLE kiltau_translationstatus_confirmation (
                content_repository_id VARCHAR(16) NOT NULL,
                node_aggregate_id VARCHAR(64) NOT NULL,
                target_hash VARBINARY(32) NOT NULL,
                property VARCHAR(255) NOT NULL,
                source_value_hash CHAR(64) NOT NULL,
                user_id VARCHAR(64) NOT NULL,
                confirmed_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
                PRIMARY KEY (content_repository_id, node_aggregate_id, target_hash, property)
            ) DEFAULT CHARACTER SET ascii COLLATE `ascii_bin` ENGINE = InnoDB
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Migration can only be executed on MySQL or MariaDB.');

        $this->addSql('DROP TABLE kiltau_translationstatus_confirmation');
    }
}
