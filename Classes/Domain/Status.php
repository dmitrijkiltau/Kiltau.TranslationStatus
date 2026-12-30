<?php

declare(strict_types=1);

namespace Kiltau\TranslationStatus\Domain;

/**
 * The state of a translation. The first two apply to a page or an element, the others to a property.
 */
enum Status: string
{
    case MissingPage = 'missingPage';
    case MissingElement = 'missingElement';
    case Outdated = 'outdated';
    case Untranslated = 'untranslated';
    case UpToDate = 'upToDate';
}
