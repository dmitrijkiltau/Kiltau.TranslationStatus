<?php

declare(strict_types=1);

namespace Kiltau\TranslationStatus\Domain;

use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\Flow\Annotations as Flow;

/**
 * What one page is lacking in one language
 */
#[Flow\Proxy(false)]
final readonly class PageReport
{
    /**
     * @param Node $document in the source language
     * @param list<Node> $ancestors the documents above, the site first
     * @param list<ElementReport> $elements
     */
    public function __construct(
        public Node $document,
        public array $ancestors,
        public DimensionSpacePoint $target,
        public bool $isMissing,
        public array $elements,
    ) {
    }

    public function isUpToDate(): bool
    {
        return !$this->isMissing && $this->elements === [];
    }

    /**
     * @return array<string,int> number of findings by status value, only those that occur
     */
    public function counts(): array
    {
        $counts = [];
        $statuses = $this->isMissing ? [Status::MissingPage] : [];
        foreach ($this->elements as $element) {
            if ($element->isMissing) {
                $statuses[] = Status::MissingElement;
            }
            foreach ($element->properties as $property) {
                $statuses[] = $property->status;
            }
        }
        foreach ($statuses as $status) {
            $counts[$status->value] = ($counts[$status->value] ?? 0) + 1;
        }
        return $counts;
    }

    /**
     * The properties the user may mark as up to date
     *
     * @param string|null $nodeAggregateId restricts them to one element
     * @param string|null $propertyName restricts them to one property
     * @return list<array{nodeAggregateId: string, property: PropertyReport}>
     */
    public function confirmable(?string $nodeAggregateId = null, ?string $propertyName = null): array
    {
        $result = [];
        foreach ($this->elements as $element) {
            $id = $element->node->aggregateId->value;
            if (!$element->isEditable || ($nodeAggregateId !== null && $id !== $nodeAggregateId)) {
                continue;
            }
            foreach ($element->properties as $property) {
                if ($propertyName === null || $property->name === $propertyName) {
                    $result[] = ['nodeAggregateId' => $id, 'property' => $property];
                }
            }
        }
        return $result;
    }

    /**
     * Identifies the source texts the user has seen, so nothing gets confirmed that changed in the meantime
     *
     * @param list<array{nodeAggregateId: string, property: PropertyReport}> $properties
     */
    public static function digest(array $properties): string
    {
        return hash('sha256', json_encode(array_map(
            static fn (array $item) => [$item['nodeAggregateId'], $item['property']->name, StatusRules::hash($item['property']->source)],
            $properties
        ), JSON_THROW_ON_ERROR));
    }
}
