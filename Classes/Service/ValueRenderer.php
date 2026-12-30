<?php

declare(strict_types=1);

namespace Kiltau\TranslationStatus\Service;

use Neos\Diff\Diff;
use Neos\Diff\Renderer\Html\HtmlArrayRenderer;
use Neos\Flow\Annotations as Flow;

/**
 * Renders text properties as safe HTML for editors
 */
#[Flow\Scope('singleton')]
class ValueRenderer
{
    private const int MAX_LENGTH_COMPARED_AS_A_WHOLE = 30;

    /**
     * Plain text without the markup of the original, with link targets
     */
    public function plainText(string $value): string
    {
        $text = preg_replace('/<a\b[^>]*\bhref="([^"]*)"[^>]*>(.*?)<\/a>/is', '$2 [$1]', $value) ?? $value;
        $text = preg_replace('/<br[^>]*>|<\/(p|li|h[1-6]|div|tr)>/i', "\n", $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5);
        return trim(preg_replace(['/[ \t\x{00A0}]+/u', '/\s*\n\s*/u'], [' ', "\n"], $text) ?? $text);
    }

    public function html(string $value): string
    {
        return nl2br(htmlspecialchars($this->plainText($value)));
    }

    /**
     * The source text then and now, with the difference marked
     *
     * @return array{then: string, now: string} HTML
     */
    public function compare(string $then, string $now): array
    {
        $then = $this->plainText($then);
        $now = $this->plainText($now);
        if ($then === $now) {
            return ['then' => $this->mark(null, $then), 'now' => $this->mark(null, $now)];
        }
        // a longer text is easier to check if only the difference is marked
        if ($then === '' || $now === '' || max(mb_strlen($then), mb_strlen($now)) <= self::MAX_LENGTH_COMPARED_AS_A_WHOLE) {
            return ['then' => $this->mark('del', $then), 'now' => $this->mark('ins', $now)];
        }
        $lines = ['then' => [], 'now' => []];
        // the context is large enough to keep all unchanged lines
        $diff = new Diff(explode("\n", $then), explode("\n", $now), ['context' => 100000]);
        foreach ($diff->render(new HtmlArrayRenderer()) as $group) {
            foreach ($group as $block) {
                $isChanged = $block['tag'] !== 'equal';
                array_push($lines['then'], ...$this->lines($block['base']['lines'], $isChanged ? 'del' : null));
                array_push($lines['now'], ...$this->lines($block['changed']['lines'], $isChanged ? 'ins' : null));
            }
        }
        return ['then' => implode('<br/>', $lines['then']), 'now' => implode('<br/>', $lines['now'])];
    }

    /**
     * The diff renderer escapes the lines, but does not mark lines that were added, removed or replaced entirely
     *
     * @param array<string> $lines
     * @return array<string>
     */
    private function lines(array $lines, ?string $tag): array
    {
        return array_map(
            static fn (string $line) => $tag === null || $line === '' || str_contains($line, "<$tag>") ? $line : "<$tag>$line</$tag>",
            $lines
        );
    }

    private function mark(?string $tag, string $text): string
    {
        $html = nl2br(htmlspecialchars($text));
        return $tag === null || $text === '' ? $html : "<$tag>$html</$tag>";
    }
}
