<?php

declare(strict_types=1);

namespace Kiltau\TranslationStatus\Projection;

use Doctrine\DBAL\Connection;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\EventStore\EventInterface;
use Neos\ContentRepository\Core\Feature\Common\EmbedsWorkspaceName;
use Neos\ContentRepository\Core\Feature\DimensionSpaceAdjustment\Event\DimensionSpacePointWasMoved;
use Neos\ContentRepository\Core\Feature\NodeCreation\Event\NodeAggregateWithNodeWasCreated;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\SerializedPropertyValues;
use Neos\ContentRepository\Core\Feature\NodeModification\Event\NodePropertiesWereSet;
use Neos\ContentRepository\Core\Feature\NodeVariation\Event\NodeGeneralizationVariantWasCreated;
use Neos\ContentRepository\Core\Feature\NodeVariation\Event\NodePeerVariantWasCreated;
use Neos\ContentRepository\Core\Feature\NodeVariation\Event\NodeSpecializationVariantWasCreated;
use Neos\ContentRepository\Core\Feature\WorkspacePublication\Event\WorkspaceWasPublished;
use Neos\ContentRepository\Core\Projection\ProjectionInterface;
use Neos\ContentRepository\Core\Projection\ProjectionStatus;
use Neos\EventStore\Model\EventEnvelope;
use Neos\Flow\Annotations as Flow;

/**
 * Records for each translated property the source value it was last saved against.
 *
 * Only events on the live workspace are read, and only the projection's own tables are used: during a replay,
 * everything else already shows the final state.
 *
 * Removals, moves, hiding and type changes are not recorded. The read side takes structure and visibility from the
 * content graph, so rows that are left over are never shown.
 *
 * @internal use {@see TranslationFinder} to read
 * @implements ProjectionInterface<TranslationFinder>
 */
#[Flow\Proxy(false)]
final readonly class TranslationProjection implements ProjectionInterface
{
    private TranslationFinder $finder;

    public function __construct(
        private Connection $dbal,
        private TranslationTables $tables,
        string $languageDimension,
        string $sourceLanguage,
    ) {
        $this->finder = new TranslationFinder(
            $dbal,
            $tables,
            $languageDimension,
            DimensionSpacePoint::fromArray([$languageDimension => $sourceLanguage]),
        );
    }

    public function setUp(): void
    {
        foreach ($this->tables->requiredSqlStatements($this->dbal) as $statement) {
            $this->dbal->executeStatement($statement);
        }
    }

    public function status(): ProjectionStatus
    {
        try {
            $statements = $this->tables->requiredSqlStatements($this->dbal);
        } catch (\Throwable $e) {
            return ProjectionStatus::error(sprintf('Failed to determine required SQL statements: %s', $e->getMessage()));
        }
        return $statements === []
            ? ProjectionStatus::ok()
            : ProjectionStatus::setupRequired("The following SQL statements are required:\n" . implode("\n", $statements));
    }

    public function resetState(): void
    {
        foreach ($this->tables->all() as $table) {
            $this->dbal->executeStatement($this->dbal->getDatabasePlatform()->getTruncateTableSQL($table));
        }
    }

    public function getState(): TranslationFinder
    {
        return $this->finder;
    }

    public function apply(EventInterface $event, EventEnvelope $eventEnvelope): void
    {
        if ($event instanceof WorkspaceWasPublished) {
            if ($event->targetWorkspaceName->isLive()) {
                $this->whenWorkspaceWasPublished($eventEnvelope);
            }
            return;
        }
        if (!$event instanceof EmbedsWorkspaceName || !$event->getWorkspaceName()->isLive()) {
            return;
        }
        match ($event::class) {
            NodeAggregateWithNodeWasCreated::class => $this->whenNodeWasCreated($event),
            NodePropertiesWereSet::class => $this->whenPropertiesWereSet($event, $eventEnvelope),
            NodePeerVariantWasCreated::class => $this->whenVariantWasCreated($event->nodeAggregateId->value, $event->sourceOrigin, $event->peerOrigin, $eventEnvelope),
            NodeSpecializationVariantWasCreated::class => $this->whenVariantWasCreated($event->nodeAggregateId->value, $event->sourceOrigin, $event->specializationOrigin, $eventEnvelope),
            NodeGeneralizationVariantWasCreated::class => $this->whenVariantWasCreated($event->nodeAggregateId->value, $event->sourceOrigin, $event->generalizationOrigin, $eventEnvelope),
            DimensionSpacePointWasMoved::class => $this->whenDimensionSpacePointWasMoved($event),
            default => null,
        };
    }

    private function whenNodeWasCreated(NodeAggregateWithNodeWasCreated $event): void
    {
        $nodeAggregateId = $event->nodeAggregateId->value;
        foreach (self::serialized($event->initialPropertyValues) as $property => $value) {
            if ($value['type'] === 'string') {
                $this->setValue($nodeAggregateId, $event->originDimensionSpacePoint->hash, $property, $value['value']);
            }
        }
    }

    private function whenPropertiesWereSet(NodePropertiesWereSet $event, EventEnvelope $eventEnvelope): void
    {
        $nodeAggregateId = $event->nodeAggregateId->value;
        $originHash = $event->originDimensionSpacePoint->hash;
        $touched = [];
        foreach (self::serialized($event->propertyValues) as $property => $value) {
            if ($value['type'] === 'string') {
                $this->setValue($nodeAggregateId, $originHash, $property, $value['value']);
                $touched[] = $property;
            }
        }
        foreach ($event->propertiesToUnset as $propertyName) {
            $this->dbal->delete($this->tables->value, [
                'node_aggregate_id' => $nodeAggregateId,
                'origin_hash' => $originHash,
                'property' => $propertyName->value,
            ]);
            $touched[] = $propertyName->value;
        }
        if ($originHash === $this->finder->source->hash || $touched === []) {
            return;
        }
        $sourceValues = $this->finder->findValues($nodeAggregateId, $this->finder->source->hash);
        foreach ($touched as $property) {
            $this->setBasis($nodeAggregateId, $originHash, $property, $sourceValues[$property] ?? '', self::changesetId($eventEnvelope));
        }
    }

    /**
     * The event carries no values, the new variant is a copy of its source
     */
    private function whenVariantWasCreated(
        string $nodeAggregateId,
        OriginDimensionSpacePoint $sourceOrigin,
        OriginDimensionSpacePoint $targetOrigin,
        EventEnvelope $eventEnvelope
    ): void {
        $copied = $this->finder->findValues($nodeAggregateId, $sourceOrigin->hash);
        // the variant may have existed before and been removed
        $this->dbal->delete($this->tables->value, ['node_aggregate_id' => $nodeAggregateId, 'origin_hash' => $targetOrigin->hash]);
        foreach ($copied as $property => $value) {
            $this->setValue($nodeAggregateId, $targetOrigin->hash, $property, $value);
        }

        if ($targetOrigin->hash === $this->finder->source->hash) {
            // written in the other language first: that one is what the new source was made from
            $translationHash = $sourceOrigin->hash;
            $basis = $copied;
        } else {
            $translationHash = $targetOrigin->hash;
            $basis = $this->finder->findValues($nodeAggregateId, $this->finder->source->hash);
        }
        $this->dbal->delete($this->tables->basis, ['node_aggregate_id' => $nodeAggregateId, 'target_hash' => $translationHash]);
        foreach ($basis as $property => $value) {
            $this->setBasis($nodeAggregateId, $translationHash, $property, $value, self::changesetId($eventEnvelope));
        }
    }

    /**
     * Follows the node events of the same publish. Source and translation published together belong to each other,
     * whichever of them was saved first.
     */
    private function whenWorkspaceWasPublished(EventEnvelope $eventEnvelope): void
    {
        $basis = $this->tables->basis;
        $value = $this->tables->value;
        $this->dbal->executeStatement(
            "UPDATE $basis SET source_value = COALESCE((
                SELECT v.value FROM $value v
                WHERE v.node_aggregate_id = $basis.node_aggregate_id AND v.origin_hash = :hash AND v.property = $basis.property
            ), '') WHERE changeset_id = :changeset",
            ['hash' => $this->finder->source->hash, 'changeset' => self::changesetId($eventEnvelope)]
        );
    }

    private function whenDimensionSpacePointWasMoved(DimensionSpacePointWasMoved $event): void
    {
        $this->dbal->update($this->tables->value, ['origin_hash' => $event->target->hash], ['origin_hash' => $event->source->hash]);
        $this->dbal->update($this->tables->basis, ['target_hash' => $event->target->hash], ['target_hash' => $event->source->hash]);
    }

    private function setValue(string $nodeAggregateId, string $originHash, string $property, string $value): void
    {
        $key = ['node_aggregate_id' => $nodeAggregateId, 'origin_hash' => $originHash, 'property' => $property];
        $this->dbal->delete($this->tables->value, $key);
        $this->dbal->insert($this->tables->value, [...$key, 'value' => $value]);
    }

    private function setBasis(string $nodeAggregateId, string $targetHash, string $property, string $sourceValue, string $changesetId): void
    {
        $key = ['node_aggregate_id' => $nodeAggregateId, 'target_hash' => $targetHash, 'property' => $property];
        $this->dbal->delete($this->tables->basis, $key);
        $this->dbal->insert($this->tables->basis, [...$key, 'source_value' => $sourceValue, 'changeset_id' => $changesetId]);
    }

    /**
     * All events of one command share a correlation id. Imported events may have none.
     */
    private static function changesetId(EventEnvelope $eventEnvelope): string
    {
        return $eventEnvelope->event->correlationId->value ?? $eventEnvelope->event->id->value;
    }

    /**
     * @return array<string,array{value: mixed, type: string}>
     */
    private static function serialized(SerializedPropertyValues $values): array
    {
        return json_decode(json_encode($values, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }
}
