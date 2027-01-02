<?php

declare(strict_types=1);

namespace Kiltau\TranslationStatus\Service;

use Kiltau\TranslationStatus\Domain\Block;
use Kiltau\TranslationStatus\Domain\ElementReport;
use Kiltau\TranslationStatus\Domain\PageReport;
use Kiltau\TranslationStatus\Domain\PropertyReport;
use Kiltau\TranslationStatus\Domain\Status;
use Kiltau\TranslationStatus\Projection\TranslationFinder;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAddress;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;

/**
 * Turns reports into what the Fusion components show
 */
#[Flow\Scope('singleton')]
class Presenter
{
    #[Flow\Inject]
    protected Labels $labels;

    #[Flow\Inject]
    protected ValueRenderer $valueRenderer;

    /**
     * The list as a tree: the pages with findings, and the pages above them for context
     *
     * @param list<PageReport> $pages in the order of the node tree
     * @param Status|null $status only pages with such a finding, NULL for any
     * @return list<array<string,mixed>>
     */
    public function tree(ContentRepository $contentRepository, array $pages, ?Status $status, bool $showLanguage): array
    {
        $rows = [];
        $listed = [];
        foreach ($pages as $page) {
            if ($page->isUpToDate() || ($status !== null && !isset($page->counts()[$status->value]))) {
                continue;
            }
            foreach ($page->ancestors as $depth => $ancestor) {
                $key = $page->target->hash . $ancestor->aggregateId->value;
                if (!isset($listed[$key])) {
                    $listed[$key] = true;
                    $rows[] = [
                        'isContext' => true,
                        'depth' => $depth,
                        'label' => $this->labels->node($ancestor),
                        'icon' => $this->icon($contentRepository, $ancestor),
                    ];
                }
            }
            $listed[$page->target->hash . $page->document->aggregateId->value] = true;
            $rows[] = [
                ...$this->page($contentRepository, $page),
                'language' => $showLanguage ? $this->labels->language($contentRepository, $page->target) : null,
            ];
        }
        return $rows;
    }

    /**
     * A row of the list
     *
     * @return array<string,mixed>
     */
    public function page(ContentRepository $contentRepository, PageReport $page): array
    {
        $documentId = $page->document->aggregateId->value;
        // a missing translation can only be created from the page in the source language
        $editorDimension = $page->isMissing
            ? $contentRepository->projectionState(TranslationFinder::class)->source
            : $page->target;
        $counts = [];
        $findings = $page->counts();
        foreach (Status::cases() as $status) {
            if (isset($findings[$status->value])) {
                $counts[] = ['status' => $status->value, 'count' => $findings[$status->value]];
            }
        }
        return [
            'isContext' => false,
            'id' => substr(md5($documentId . $page->target->hash), 0, 12),
            'depth' => count($page->ancestors),
            'label' => $this->labels->node($page->document),
            'icon' => $this->icon($contentRepository, $page->document),
            'language' => null,
            'isMissing' => $page->isMissing,
            'counts' => $counts,
            'nodeAddress' => $this->nodeAddress($contentRepository, $page, $editorDimension),
            'detailsArguments' => ['document' => $documentId, 'dimension' => $page->target->hash],
        ];
    }

    /**
     * The findings of an opened page: the missing blocks, the blocks only the translation has, and one row for each
     * property that needs attention
     *
     * @param array<string,true> $added ids of the missing elements the user has added in their workspace
     * @return array<string,mixed>
     */
    public function details(ContentRepository $contentRepository, PageReport $page, array $added): array
    {
        $finder = $contentRepository->projectionState(TranslationFinder::class);
        $confirmable = $page->confirmable();
        $rows = [];
        foreach ($page->elements as $element) {
            if (!$element->isMissing) {
                array_push($rows, ...$this->rows($contentRepository, $page, $element));
            }
        }
        return [
            'sourceLanguage' => $this->labels->language($contentRepository, $finder->source),
            'language' => $this->labels->language($contentRepository, $page->target),
            'isUpToDate' => $page->isUpToDate(),
            'isMissing' => $page->isMissing,
            'missingBlocks' => array_map(
                fn (array $block) => $this->missingBlock($contentRepository, $page, $block['element'], $block['inside'], $added),
                $page->missingBlocks()
            ),
            'translationOnlyBlocks' => array_map(
                fn (Block $block) => [
                    ...$this->block($contentRepository, $block->node, $block->inside),
                    'editorArguments' => $this->editorArguments($contentRepository, $page, $block->node, $page->target),
                ],
                $page->translationOnly
            ),
            'rows' => $rows,
            'confirmArguments' => count($confirmable) < 2 ? null : [
                'document' => $page->document->aggregateId->value,
                'dimension' => $page->target->hash,
                'seen' => PageReport::digest($confirmable),
            ],
        ];
    }

    /**
     * @param list<Node> $inside
     * @param array<string,true> $added
     * @return array<string,mixed>
     */
    private function missingBlock(
        ContentRepository $contentRepository,
        PageReport $page,
        ElementReport $element,
        array $inside,
        array $added,
    ): array {
        $isAdded = isset($added[$element->node->aggregateId->value]);
        return [
            ...$this->block($contentRepository, $element->node, $inside),
            'isMissing' => true,
            'isAdded' => $isAdded,
            // a missing element can only be shown in the source language, unless the user has added it
            'editorArguments' => $this->editorArguments(
                $contentRepository,
                $page,
                $element->node,
                $isAdded ? $page->target : $contentRepository->projectionState(TranslationFinder::class)->source,
            ),
            'addArguments' => !$element->isAddable || $isAdded ? null : [
                'document' => $page->document->aggregateId->value,
                'dimension' => $page->target->hash,
                'node' => $element->node->aggregateId->value,
            ],
        ];
    }

    /**
     * What names a block. Containers are usually called after their type, so the names of what is inside tell blocks
     * apart.
     *
     * @param list<Node> $inside
     * @return array{icon: string, label: string, typeLabel: string, names: string, insideCount: int}
     */
    private function block(ContentRepository $contentRepository, Node $node, array $inside): array
    {
        $names = [];
        foreach ($inside as $child) {
            $label = $this->labels->node($child);
            if ($label !== '' && $label !== $this->typeLabel($contentRepository, $child)) {
                $names[$label] = true;
            }
        }
        $names = array_keys($names);
        $label = $this->labels->node($node);
        $typeLabel = $this->typeLabel($contentRepository, $node);
        return [
            'icon' => $this->icon($contentRepository, $node),
            'label' => $label,
            'typeLabel' => $typeLabel === $label ? '' : $typeLabel,
            'names' => implode(' · ', array_slice($names, 0, 3)) . (count($names) > 3 ? ' · …' : ''),
            'insideCount' => count($inside),
        ];
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function rows(ContentRepository $contentRepository, PageReport $page, ElementReport $element): array
    {
        $nodeType = $contentRepository->getNodeTypeManager()->getNodeType($element->node->nodeTypeName);
        $typeLabel = $this->labels->nodeType($nodeType);
        $icon = $this->icon($contentRepository, $element->node);
        $isDocument = $element->node->aggregateId->equals($page->document->aggregateId);
        // the row of the page has its own button
        $editorArguments = $isDocument ? null : $this->editorArguments($contentRepository, $page, $element->node, $page->target);
        $nodeAggregateId = $element->node->aggregateId->value;
        return array_map(function (PropertyReport $property) use ($page, $element, $nodeType, $typeLabel, $icon, $nodeAggregateId, $isDocument, $editorArguments) {
            $label = $this->labels->property($nodeType, $property->name);
            $source = $this->valueRenderer->html($property->source);
            $before = null;
            $isFormattingOnly = false;
            if ($property->status === Status::Outdated) {
                $isFormattingOnly = $this->valueRenderer->plainText($property->basis) === $this->valueRenderer->plainText($property->source);
                if (!$isFormattingOnly) {
                    ['then' => $before, 'now' => $source] = $this->valueRenderer->compare($property->basis, $property->source);
                }
            }
            return [
                'editorArguments' => $editorArguments,
                'icon' => $icon,
                'label' => $label,
                // the icon stands for the page itself, and "Text" of a "Text" says nothing
                'typeLabel' => $isDocument || $typeLabel === $label ? '' : $typeLabel,
                'status' => $property->status->value,
                'source' => $source,
                'before' => $before,
                'isFormattingOnly' => $isFormattingOnly,
                // NULL if it is the same as the source, which is not worth repeating
                'target' => $property->status === Status::Untranslated ? null : $this->valueRenderer->html($property->target),
                'confirmArguments' => !$element->isEditable ? null : [
                    'document' => $page->document->aggregateId->value,
                    'dimension' => $page->target->hash,
                    'node' => $nodeAggregateId,
                    'property' => $property->name,
                    'seen' => PageReport::digest($page->confirmable($nodeAggregateId, $property->name)),
                ],
            ];
        }, $element->properties);
    }

    /**
     * @return array{node: string, block: string}
     */
    private function editorArguments(ContentRepository $contentRepository, PageReport $page, Node $node, DimensionSpacePoint $dimension): array
    {
        return [
            'node' => $this->nodeAddress($contentRepository, $page, $dimension),
            'block' => $node->aggregateId->value,
        ];
    }

    /**
     * The editor can only be opened on a page
     */
    private function nodeAddress(ContentRepository $contentRepository, PageReport $page, DimensionSpacePoint $dimension): string
    {
        return NodeAddress::create(
            $contentRepository->id,
            WorkspaceName::forLive(),
            $dimension,
            $page->document->aggregateId,
        )->toJson();
    }

    private function typeLabel(ContentRepository $contentRepository, Node $node): string
    {
        return $this->labels->nodeType($contentRepository->getNodeTypeManager()->getNodeType($node->nodeTypeName));
    }

    private function icon(ContentRepository $contentRepository, Node $node): string
    {
        return $contentRepository->getNodeTypeManager()->getNodeType($node->nodeTypeName)?->getConfiguration('ui.icon') ?? 'square';
    }
}
