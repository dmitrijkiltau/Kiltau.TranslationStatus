<?php

declare(strict_types=1);

namespace Kiltau\TranslationStatus\Projection;

use Doctrine\DBAL\Connection;
use Neos\ContentRepository\Core\Factory\SubscriberFactoryDependencies;
use Neos\ContentRepository\Core\Projection\ProjectionFactoryInterface;

/**
 * @implements ProjectionFactoryInterface<TranslationProjection>
 */
class TranslationProjectionFactory implements ProjectionFactoryInterface
{
    public function __construct(
        private readonly Connection $dbal,
    ) {
    }

    /**
     * @param array<string,mixed> $options
     */
    public function build(
        SubscriberFactoryDependencies $projectionFactoryDependencies,
        array $options,
    ): TranslationProjection {
        return new TranslationProjection(
            $this->dbal,
            TranslationTables::forContentRepository($projectionFactoryDependencies->contentRepositoryId),
            $options['languageDimension'] ?? 'language',
            $options['sourceLanguage'] ?? 'en',
        );
    }
}
