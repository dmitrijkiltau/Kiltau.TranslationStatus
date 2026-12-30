<?php

declare(strict_types=1);

namespace Kiltau\TranslationStatus\Projection;

use Doctrine\DBAL\Connection;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\Projection\ProjectionStateInterface;
use Neos\Flow\Annotations as Flow;

/**
 * Reads what the projection has recorded
 */
#[Flow\Proxy(false)]
final readonly class TranslationFinder implements ProjectionStateInterface
{
    public function __construct(
        private Connection $dbal,
        private TranslationTables $tables,
        public string $languageDimension,
        /** The dimension space point everything is translated from */
        public DimensionSpacePoint $source,
    ) {
    }

    /**
     * @return array<string,string> values by property name
     */
    public function findValues(string $nodeAggregateId, string $originHash): array
    {
        return $this->dbal->fetchAllKeyValue(
            'SELECT property, value FROM ' . $this->tables->value . ' WHERE node_aggregate_id = :id AND origin_hash = :hash',
            ['id' => $nodeAggregateId, 'hash' => $originHash]
        );
    }

    /**
     * The source values the translations of one language are based on
     *
     * @return array<string,array<string,string>> by node aggregate id and property name
     */
    public function findBasis(string $targetHash): array
    {
        $rows = $this->dbal->iterateAssociative(
            'SELECT node_aggregate_id, property, source_value FROM ' . $this->tables->basis . ' WHERE target_hash = :hash',
            ['hash' => $targetHash]
        );
        $basis = [];
        foreach ($rows as $row) {
            $basis[$row['node_aggregate_id']][$row['property']] = $row['source_value'];
        }
        return $basis;
    }
}
