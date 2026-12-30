<?php

declare(strict_types=1);

namespace Kiltau\TranslationStatus\Domain;

use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\Flow\Annotations as Flow;

/**
 * A content node, or the document itself, that needs attention
 */
#[Flow\Proxy(false)]
final readonly class ElementReport
{
    /**
     * @param Node $node in the source language
     * @param list<PropertyReport> $properties empty if the element is missing
     * @param bool $isEditable whether the user may change the translation
     */
    public function __construct(
        public Node $node,
        public bool $isMissing,
        public array $properties,
        public bool $isEditable = false,
    ) {
    }
}
