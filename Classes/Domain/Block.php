<?php

declare(strict_types=1);

namespace Kiltau\TranslationStatus\Domain;

use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\Flow\Annotations as Flow;

/**
 * An element together with what is inside it
 */
#[Flow\Proxy(false)]
final readonly class Block
{
    /**
     * @param list<Node> $inside all elements below, in the order of the page
     */
    public function __construct(
        public Node $node,
        public array $inside,
    ) {
    }
}
