<?php

declare(strict_types=1);

namespace Kiltau\TranslationStatus\Service;

use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\Dimension\ContentDimensionId;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\NodeType\NodeType;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\I18n\EelHelper\TranslationHelper;
use Neos\Neos\Domain\NodeLabel\NodeLabelGeneratorInterface;

/**
 * Turns identifiers into names an editor knows
 */
#[Flow\Scope('singleton')]
class Labels
{
    #[Flow\Inject]
    protected NodeLabelGeneratorInterface $nodeLabelGenerator;

    /**
     * @param array<int|string,string|int> $arguments
     */
    public function translate(string $id, array $arguments = []): string
    {
        return (string)(new TranslationHelper())->translate($id, null, $arguments, 'Main', 'Kiltau.TranslationStatus');
    }

    /**
     * Labels in the node type configuration are either plain text or a "Package:Source:id" shorthand
     */
    public function translateConfigured(string $label): string
    {
        return (string)((new TranslationHelper())->translate($label) ?: $label);
    }

    public function node(Node $node): string
    {
        return trim(html_entity_decode(strip_tags($this->nodeLabelGenerator->getLabel($node)), ENT_QUOTES | ENT_HTML5));
    }

    public function nodeType(?NodeType $nodeType): string
    {
        return $nodeType === null ? '' : $this->translateConfigured($nodeType->getLabel());
    }

    public function property(?NodeType $nodeType, string $name): string
    {
        $label = $nodeType?->getConfiguration('properties.' . $name . '.ui.label');
        return is_string($label) && $label !== '' ? $this->translateConfigured($label) : $name;
    }

    public function language(ContentRepository $contentRepository, DimensionSpacePoint $dimensionSpacePoint): string
    {
        $labels = [];
        foreach ($dimensionSpacePoint->coordinates as $dimensionId => $value) {
            $label = $contentRepository->getContentDimensionSource()
                ->getDimension(new ContentDimensionId($dimensionId))
                ?->getValue($value)
                ?->configuration['label'] ?? $value;
            $labels[] = $this->translateConfigured($label);
        }
        return implode(', ', $labels);
    }
}
