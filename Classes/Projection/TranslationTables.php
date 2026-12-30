<?php

declare(strict_types=1);

namespace Kiltau\TranslationStatus\Projection;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Dbal\DbalSchemaDiff;
use Neos\ContentRepository\Dbal\DbalSchemaFactory;
use Neos\Flow\Annotations as Flow;

/**
 * Names and schema of the tables this projection owns
 *
 * @internal
 */
#[Flow\Proxy(false)]
final readonly class TranslationTables
{
    private function __construct(
        /** Current values of the string properties on the live workspace */
        public string $value,
        /** The source value each translated property was last saved against */
        public string $basis,
    ) {
    }

    public static function forContentRepository(ContentRepositoryId $contentRepositoryId): self
    {
        $prefix = sprintf('cr_%s_p_kiltau_translation', $contentRepositoryId->value);
        return new self($prefix . '_value', $prefix . '_basis');
    }

    /**
     * @return list<string>
     */
    public function all(): array
    {
        return [$this->value, $this->basis];
    }

    /**
     * @return array<string>
     */
    public function requiredSqlStatements(Connection $dbal): array
    {
        $platform = $dbal->getDatabasePlatform();
        return DbalSchemaDiff::determineRequiredSqlStatements($dbal, DbalSchemaFactory::createSchemaWithTables($dbal, [
            $this->valueTable($platform),
            $this->basisTable($platform),
        ]));
    }

    private function valueTable(AbstractPlatform $platform): Table
    {
        $table = new Table($this->value, [
            DbalSchemaFactory::columnForNodeAggregateId('node_aggregate_id', $platform),
            DbalSchemaFactory::columnForDimensionSpacePointHash('origin_hash', $platform),
            self::asciiColumn('property', 255, $platform),
            DbalSchemaFactory::columnForGenericText('value', $platform),
        ]);
        $table->setPrimaryKey(['node_aggregate_id', 'origin_hash', 'property']);
        return $table;
    }

    private function basisTable(AbstractPlatform $platform): Table
    {
        $table = new Table($this->basis, [
            DbalSchemaFactory::columnForNodeAggregateId('node_aggregate_id', $platform),
            DbalSchemaFactory::columnForDimensionSpacePointHash('target_hash', $platform),
            self::asciiColumn('property', 255, $platform),
            DbalSchemaFactory::columnForGenericText('source_value', $platform),
            // the correlation id of the event, or its own id if it has none
            self::asciiColumn('changeset_id', 40, $platform),
        ]);
        $table->setPrimaryKey(['node_aggregate_id', 'target_hash', 'property']);
        $table->addIndex(['changeset_id']);
        $table->addIndex(['target_hash']);
        return $table;
    }

    private static function asciiColumn(string $name, int $length, AbstractPlatform $platform): Column
    {
        $column = (new Column($name, Type::getType(Types::STRING)))->setNotnull(true)->setLength($length);
        if ($platform instanceof AbstractMySQLPlatform) {
            $column->setPlatformOption('charset', 'ascii')->setPlatformOption('collation', 'ascii_bin');
        }
        return $column;
    }
}
