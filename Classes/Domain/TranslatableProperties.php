<?php

declare(strict_types=1);

namespace Kiltau\TranslationStatus\Domain;

use Neos\Flow\Annotations as Flow;

/**
 * Which properties hold text that is translated: string properties an editor writes inline or into a text field.
 * A property can decide for itself with "options.translationStatus.translate".
 */
#[Flow\Proxy(false)]
final class TranslatableProperties
{
    private const array TEXT_EDITORS = [
        'Neos.Neos/Inspector/Editors/TextFieldEditor',
        'Neos.Neos/Inspector/Editors/TextAreaEditor',
    ];

    /**
     * @param array<string,mixed> $nodeTypeConfiguration the full configuration of a node type
     * @return list<string>
     */
    public static function ofNodeType(array $nodeTypeConfiguration): array
    {
        $names = [];
        foreach ($nodeTypeConfiguration['properties'] ?? [] as $name => $configuration) {
            if (is_array($configuration) && self::isTranslatable((string)$name, $configuration)) {
                $names[] = (string)$name;
            }
        }
        return $names;
    }

    /**
     * @param array<string,mixed> $configuration of the property
     */
    private static function isTranslatable(string $name, array $configuration): bool
    {
        // a property of the node aggregate has the same value in every language
        if (($configuration['type'] ?? 'string') !== 'string'
            || ($configuration['scope'] ?? null) === 'nodeAggregate'
            || str_starts_with($name, '_')
        ) {
            return false;
        }
        $translate = $configuration['options']['translationStatus']['translate'] ?? null;
        if (is_bool($translate)) {
            return $translate;
        }
        return ($configuration['ui']['inlineEditable'] ?? false) === true
            || in_array($configuration['ui']['inspector']['editor'] ?? null, self::TEXT_EDITORS, true);
    }
}
