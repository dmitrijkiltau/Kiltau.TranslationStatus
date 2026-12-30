<?php

declare(strict_types=1);

namespace Kiltau\TranslationStatus\Domain;

use Neos\Flow\Annotations as Flow;

/**
 * A property whose translation needs attention
 */
#[Flow\Proxy(false)]
final readonly class PropertyReport
{
    public function __construct(
        public string $name,
        public Status $status,
        /** the current source text */
        public string $source,
        /** the source text the translation was last saved against */
        public string $basis,
        public string $target,
    ) {
    }
}
