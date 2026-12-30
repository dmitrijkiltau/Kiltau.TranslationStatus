<?php

declare(strict_types=1);

namespace Kiltau\TranslationStatus\Tests\Unit;

use Kiltau\TranslationStatus\Domain\Status;
use Kiltau\TranslationStatus\Domain\StatusRules;
use Kiltau\TranslationStatus\Domain\TranslatableProperties;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class StatusRulesTest extends TestCase
{
    #[Test]
    public function aDocumentWithoutVariantIsAMissingPage(): void
    {
        self::assertSame(Status::MissingPage, StatusRules::ofNodeWithoutVariant(true, false));
    }

    #[Test]
    public function aContentNodeWithoutVariantIsAMissingElement(): void
    {
        self::assertSame(Status::MissingElement, StatusRules::ofNodeWithoutVariant(false, false));
    }

    #[Test]
    public function aTetheredNodeIsNotReported(): void
    {
        self::assertNull(StatusRules::ofNodeWithoutVariant(false, true));
    }

    /**
     * @return iterable<string,array{string|null, string|null, string|null, string|null, Status}>
     */
    public static function properties(): iterable
    {
        $confirmed = StatusRules::hash('Hello');
        yield 'confirmed, although outdated' => ['Hello', 'Hallo', 'Hi', $confirmed, Status::UpToDate];
        yield 'confirmed, although untranslated' => ['Hello', 'Hello', 'Hello', $confirmed, Status::UpToDate];
        yield 'source changed since the confirmation' => ['Hello!', 'Hallo', 'Hello', $confirmed, Status::Outdated];
        yield 'source differs from the basis' => ['Hello', 'Hallo', 'Hi', null, Status::Outdated];
        yield 'outdated wins over untranslated' => ['Hello', 'Hello', 'Hi', null, Status::Outdated];
        yield 'target equals the source' => ['Hello', 'Hello', 'Hello', null, Status::Untranslated];
        yield 'translated' => ['Hello', 'Hallo', 'Hello', null, Status::UpToDate];
        yield 'change that was reverted' => ['Hello', 'Hallo', 'Hello', null, Status::UpToDate];
        yield 'both empty' => ['', '', '', null, Status::UpToDate];
        yield 'missing counts as empty' => [null, '', null, null, Status::UpToDate];
        yield 'missing basis counts as empty' => ['Hello', 'Hallo', null, null, Status::Outdated];
        yield 'source was cleared' => [null, 'Hallo', 'Hello', null, Status::Outdated];
        yield 'target only' => [null, 'Hallo', null, null, Status::UpToDate];
    }

    #[Test]
    #[DataProvider('properties')]
    public function theStatusOfAProperty(?string $source, ?string $target, ?string $basis, ?string $confirmed, Status $expected): void
    {
        self::assertSame($expected, StatusRules::ofProperty($source, $target, $basis, $confirmed));
    }

    #[Test]
    public function onlyTextIsTranslated(): void
    {
        $textField = ['inspector' => ['editor' => 'Neos.Neos/Inspector/Editors/TextFieldEditor']];
        self::assertSame(['inline', 'field', 'area', 'forced'], TranslatableProperties::ofNodeType(['properties' => [
            'inline' => ['type' => 'string', 'ui' => ['inlineEditable' => true]],
            'field' => ['type' => 'string', 'ui' => $textField],
            'area' => ['type' => 'string', 'ui' => ['inspector' => ['editor' => 'Neos.Neos/Inspector/Editors/TextAreaEditor']]],
            'select' => ['type' => 'string', 'ui' => ['inspector' => ['editor' => 'Neos.Neos/Inspector/Editors/SelectBoxEditor']]],
            'hidden' => ['type' => 'string'],
            'number' => ['type' => 'integer', 'ui' => $textField],
            'shared' => ['type' => 'string', 'scope' => 'nodeAggregate', 'ui' => $textField],
            '_internal' => ['type' => 'string', 'ui' => $textField],
            'excluded' => ['type' => 'string', 'ui' => $textField, 'options' => ['translationStatus' => ['translate' => false]]],
            'forced' => ['type' => 'string', 'options' => ['translationStatus' => ['translate' => true]]],
        ]]));
    }
}
