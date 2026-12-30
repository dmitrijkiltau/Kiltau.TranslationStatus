<?php

declare(strict_types=1);

namespace Kiltau\TranslationStatus\Tests\Unit;

use Doctrine\DBAL\DriverManager;
use Kiltau\TranslationStatus\Projection\TranslationFinder;
use Kiltau\TranslationStatus\Projection\TranslationProjection;
use Kiltau\TranslationStatus\Projection\TranslationTables;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\EventStore\EventInterface;
use Neos\ContentRepository\Core\Feature\DimensionSpaceAdjustment\Event\DimensionSpacePointWasMoved;
use Neos\ContentRepository\Core\Feature\NodeCreation\Event\NodeAggregateWithNodeWasCreated;
use Neos\ContentRepository\Core\Feature\NodeModification\Event\NodePropertiesWereSet;
use Neos\ContentRepository\Core\Feature\NodeVariation\Event\NodePeerVariantWasCreated;
use Neos\ContentRepository\Core\Feature\WorkspacePublication\Event\WorkspaceWasPublished;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\EventStore\Model\Event;
use Neos\EventStore\Model\Event\CorrelationId;
use Neos\EventStore\Model\Event\EventData;
use Neos\EventStore\Model\Event\EventId;
use Neos\EventStore\Model\Event\EventType;
use Neos\EventStore\Model\Event\SequenceNumber;
use Neos\EventStore\Model\Event\StreamName;
use Neos\EventStore\Model\Event\Version;
use Neos\EventStore\Model\EventEnvelope;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TranslationProjectionTest extends TestCase
{
    private const array EN = ['language' => 'en'];
    private const array DE = ['language' => 'de'];

    private TranslationProjection $projection;
    private TranslationFinder $finder;
    private int $sequenceNumber = 0;

    protected function setUp(): void
    {
        $this->projection = new TranslationProjection(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]),
            TranslationTables::forContentRepository(ContentRepositoryId::fromString('test')),
            'language',
            'en',
        );
        $this->projection->setUp();
        $this->finder = $this->projection->getState();
    }

    #[Test]
    public function onlyLiveEventsAreRecorded(): void
    {
        $this->create('a', self::EN, ['title' => 'Hello'], workspace: 'user-jane');

        self::assertSame([], $this->values('a', self::EN));
    }

    #[Test]
    public function onlyStringsAreStored(): void
    {
        $this->create('a', self::EN, ['title' => 'Hello', 'level' => 2]);

        self::assertSame(['title' => 'Hello'], $this->values('a', self::EN));
    }

    #[Test]
    public function aNewTranslationIsBasedOnTheCurrentSource(): void
    {
        $this->create('a', self::EN, ['title' => 'Hello']);
        $this->vary('a', self::EN, self::DE);

        self::assertSame(['title' => 'Hello'], $this->values('a', self::DE));
        self::assertSame(['a' => ['title' => 'Hello']], $this->basis(self::DE));
    }

    #[Test]
    public function aChangedSourceLeavesTheBasis(): void
    {
        $this->create('a', self::EN, ['title' => 'Hello']);
        $this->vary('a', self::EN, self::DE);
        $this->set('a', self::EN, ['title' => 'Hi']);

        self::assertSame(['title' => 'Hi'], $this->values('a', self::EN));
        self::assertSame(['a' => ['title' => 'Hello']], $this->basis(self::DE));
    }

    #[Test]
    public function savingTheTranslationRenewsTheBasisOfTheTouchedPropertiesOnly(): void
    {
        $this->create('a', self::EN, ['title' => 'Hello', 'text' => 'World']);
        $this->vary('a', self::EN, self::DE);
        $this->set('a', self::EN, ['title' => 'Hi', 'text' => 'Earth']);
        $this->set('a', self::DE, ['title' => 'Hallo']);

        self::assertSame(['a' => ['text' => 'World', 'title' => 'Hi']], $this->basis(self::DE));
    }

    #[Test]
    public function anUnsetTranslationIsSavedAsWell(): void
    {
        $this->create('a', self::EN, ['title' => 'Hello']);
        $this->vary('a', self::EN, self::DE);
        $this->set('a', self::EN, ['title' => 'Hi']);
        $this->set('a', self::DE, [], unset: ['title']);

        self::assertSame([], $this->values('a', self::DE));
        self::assertSame(['a' => ['title' => 'Hi']], $this->basis(self::DE));
    }

    #[Test]
    public function sourceAndTranslationPublishedTogetherBelongToEachOther(): void
    {
        $this->create('a', self::EN, ['title' => 'Hello', 'text' => 'World']);
        $this->vary('a', self::EN, self::DE);
        $this->set('a', self::DE, ['title' => 'Hallo', 'text' => 'Welt'], correlation: 'publish');
        $this->set('a', self::EN, ['title' => 'Hi'], unset: ['text'], correlation: 'publish');
        $this->publish('publish');

        self::assertSame(['a' => ['text' => '', 'title' => 'Hi']], $this->basis(self::DE));
    }

    #[Test]
    public function publishingIntoAnotherWorkspaceChangesNothing(): void
    {
        $this->create('a', self::EN, ['title' => 'Hello']);
        $this->vary('a', self::EN, self::DE, correlation: 'publish');
        $this->set('a', self::EN, ['title' => 'Hi']);
        $this->publish('publish', target: 'review');

        self::assertSame(['a' => ['title' => 'Hello']], $this->basis(self::DE));
    }

    #[Test]
    public function aSourceWrittenAfterTheTranslationIsBasedOnIt(): void
    {
        $this->create('a', self::DE, ['title' => 'Hallo']);
        $this->vary('a', self::DE, self::EN);

        self::assertSame(['title' => 'Hallo'], $this->values('a', self::EN));
        self::assertSame(['a' => ['title' => 'Hallo']], $this->basis(self::DE));
        self::assertSame([], $this->basis(self::EN));
    }

    #[Test]
    public function aMovedDimensionSpacePointTakesItsRowsAlong(): void
    {
        $this->create('a', self::EN, ['title' => 'Hello']);
        $this->vary('a', self::EN, self::DE);
        $this->apply('DimensionSpacePointWasMoved', DimensionSpacePointWasMoved::fromArray([
            'workspaceName' => 'live',
            'contentStreamId' => 'cs',
            'source' => self::DE,
            'target' => ['language' => 'de_DE'],
        ]));

        self::assertSame(['title' => 'Hello'], $this->values('a', ['language' => 'de_DE']));
        self::assertSame(['a' => ['title' => 'Hello']], $this->basis(['language' => 'de_DE']));
        self::assertSame([], $this->basis(self::DE));
    }

    #[Test]
    public function aResetEmptiesTheTables(): void
    {
        $this->create('a', self::EN, ['title' => 'Hello']);
        $this->vary('a', self::EN, self::DE);
        $this->projection->resetState();

        self::assertSame([], $this->values('a', self::EN));
        self::assertSame([], $this->basis(self::DE));
    }

    /**
     * @param array<string,string> $origin
     * @return array<string,string>
     */
    private function values(string $nodeAggregateId, array $origin): array
    {
        $values = $this->finder->findValues($nodeAggregateId, DimensionSpacePoint::fromArray($origin)->hash);
        ksort($values);
        return $values;
    }

    /**
     * @param array<string,string> $target
     * @return array<string,array<string,string>>
     */
    private function basis(array $target): array
    {
        $basis = $this->finder->findBasis(DimensionSpacePoint::fromArray($target)->hash);
        foreach ($basis as &$properties) {
            ksort($properties);
        }
        return $basis;
    }

    /**
     * @param array<string,mixed> $values
     * @return array<string,array{value: mixed, type: string}>
     */
    private static function serialized(array $values): array
    {
        return array_map(
            static fn (mixed $value) => ['value' => $value, 'type' => get_debug_type($value)],
            $values
        );
    }

    /**
     * @param array<string,string> $origin
     * @param array<string,mixed> $values
     */
    private function create(string $id, array $origin, array $values, string $workspace = 'live'): void
    {
        $this->apply('NodeAggregateWithNodeWasCreated', NodeAggregateWithNodeWasCreated::fromArray([
            'workspaceName' => $workspace,
            'contentStreamId' => 'cs',
            'nodeAggregateId' => $id,
            'nodeTypeName' => 'Test:Content',
            'originDimensionSpacePoint' => $origin,
            'succeedingSiblingsForCoverage' => [['dimensionSpacePoint' => $origin, 'nodeAggregateId' => null]],
            'parentNodeAggregateId' => 'parent',
            'nodeName' => null,
            'initialPropertyValues' => self::serialized($values),
            'nodeAggregateClassification' => 'regular',
        ]));
    }

    /**
     * @param array<string,string> $origin
     * @param array<string,mixed> $values
     * @param list<string> $unset
     */
    private function set(string $id, array $origin, array $values, array $unset = [], ?string $correlation = null): void
    {
        $this->apply('NodePropertiesWereSet', NodePropertiesWereSet::fromArray([
            'workspaceName' => 'live',
            'contentStreamId' => 'cs',
            'nodeAggregateId' => $id,
            'originDimensionSpacePoint' => $origin,
            'affectedDimensionSpacePoints' => [$origin],
            'propertyValues' => self::serialized($values),
            'propertiesToUnset' => $unset,
        ]), $correlation);
    }

    /**
     * @param array<string,string> $source
     * @param array<string,string> $target
     */
    private function vary(string $id, array $source, array $target, ?string $correlation = null): void
    {
        $this->apply('NodePeerVariantWasCreated', NodePeerVariantWasCreated::fromArray([
            'workspaceName' => 'live',
            'contentStreamId' => 'cs',
            'nodeAggregateId' => $id,
            'sourceOrigin' => $source,
            'peerOrigin' => $target,
            'peerSucceedingSiblings' => [['dimensionSpacePoint' => $target, 'nodeAggregateId' => null]],
        ]), $correlation);
    }

    private function publish(string $correlation, string $target = 'live'): void
    {
        $this->apply('WorkspaceWasPublished', new WorkspaceWasPublished(
            \Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName::fromString('user-jane'),
            \Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName::fromString($target),
            \Neos\ContentRepository\Core\SharedModel\Workspace\ContentStreamId::fromString('new'),
            \Neos\ContentRepository\Core\SharedModel\Workspace\ContentStreamId::fromString('old'),
            false,
        ), $correlation);
    }

    private function apply(string $type, EventInterface $event, ?string $correlation = null): void
    {
        $this->sequenceNumber++;
        $this->projection->apply($event, new EventEnvelope(
            new Event(
                EventId::create(),
                EventType::fromString($type),
                EventData::fromString('{}'),
                correlationId: CorrelationId::fromString($correlation ?? 'command-' . $this->sequenceNumber),
            ),
            StreamName::fromString('ContentStream:cs'),
            Version::fromInteger($this->sequenceNumber),
            SequenceNumber::fromInteger($this->sequenceNumber),
            new \DateTimeImmutable(),
        ));
    }
}
