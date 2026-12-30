<?php

declare(strict_types=1);

namespace Kiltau\TranslationStatus\Service;

use Doctrine\DBAL\Connection;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\Flow\Annotations as Flow;

/**
 * The translations editors marked as up to date, together with the source value they did so for.
 * A confirmation stops applying by itself once the source changes again.
 */
#[Flow\Scope('singleton')]
class Confirmations
{
    private const string TABLE = 'kiltau_translationstatus_confirmation';

    public function __construct(
        private readonly Connection $dbal,
    ) {
    }

    /**
     * @return array<string,array<string,string>> source value hashes by node aggregate id and property name
     */
    public function findByTarget(ContentRepositoryId $contentRepositoryId, string $targetHash): array
    {
        $rows = $this->dbal->iterateAssociative(
            'SELECT node_aggregate_id, property, source_value_hash FROM ' . self::TABLE . '
                WHERE content_repository_id = :cr AND target_hash = :target',
            ['cr' => $contentRepositoryId->value, 'target' => $targetHash]
        );
        $confirmations = [];
        foreach ($rows as $row) {
            $confirmations[$row['node_aggregate_id']][$row['property']] = $row['source_value_hash'];
        }
        return $confirmations;
    }

    public function confirm(
        ContentRepositoryId $contentRepositoryId,
        string $nodeAggregateId,
        string $targetHash,
        string $property,
        string $sourceValueHash,
        string $userId,
    ): void {
        $key = [
            'content_repository_id' => $contentRepositoryId->value,
            'node_aggregate_id' => $nodeAggregateId,
            'target_hash' => $targetHash,
            'property' => $property,
        ];
        $this->dbal->transactional(function () use ($key, $sourceValueHash, $userId): void {
            $this->dbal->delete(self::TABLE, $key);
            $this->dbal->insert(self::TABLE, [
                ...$key,
                'source_value_hash' => $sourceValueHash,
                'user_id' => $userId,
                'confirmed_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
            ]);
        });
    }
}
