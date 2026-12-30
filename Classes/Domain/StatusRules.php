<?php

declare(strict_types=1);

namespace Kiltau\TranslationStatus\Domain;

use Neos\Flow\Annotations as Flow;

#[Flow\Proxy(false)]
final class StatusRules
{
    /**
     * The status of a node that has no variant in the target language, NULL if it is not reported
     */
    public static function ofNodeWithoutVariant(bool $isDocument, bool $isTethered): ?Status
    {
        if ($isDocument) {
            return Status::MissingPage;
        }
        // tethered nodes are created along with their parent, there is nothing an editor could do
        return $isTethered ? null : Status::MissingElement;
    }

    /**
     * The status of a property of an existing variant. A missing value counts as an empty string.
     *
     * @param string|null $basis the source value the translation was last saved against
     * @param string|null $confirmedHash {@see self::hash()} of the source value someone confirmed the translation for
     */
    public static function ofProperty(?string $source, ?string $target, ?string $basis, ?string $confirmedHash = null): Status
    {
        $source ??= '';
        return match (true) {
            $confirmedHash === self::hash($source) => Status::UpToDate,
            $source !== ($basis ?? '') => Status::Outdated,
            $source !== '' && $source === $target => Status::Untranslated,
            default => Status::UpToDate,
        };
    }

    public static function hash(?string $value): string
    {
        return hash('sha256', $value ?? '');
    }
}
