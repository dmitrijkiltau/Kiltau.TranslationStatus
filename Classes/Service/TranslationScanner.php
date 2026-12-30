<?php

declare(strict_types=1);

namespace Kiltau\TranslationStatus\Service;

use Kiltau\TranslationStatus\Domain\ElementReport;
use Kiltau\TranslationStatus\Domain\PageReport;
use Kiltau\TranslationStatus\Domain\PropertyReport;
use Kiltau\TranslationStatus\Domain\Status;
use Kiltau\TranslationStatus\Domain\StatusRules;
use Kiltau\TranslationStatus\Domain\TranslatableProperties;
use Kiltau\TranslationStatus\Projection\TranslationFinder;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentSubgraphInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindChildNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindSubtreeFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\Projection\ContentGraph\Subtree;
use Neos\ContentRepository\Core\Projection\ContentGraph\VisibilityConstraints;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateIds;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Security\Context;
use Neos\Neos\Domain\Repository\SiteRepository;
use Neos\Neos\Domain\Service\NodeTypeNameFactory;
use Neos\Neos\Domain\SubtreeTagging\NeosSubtreeTag;
use Neos\Neos\Domain\SubtreeTagging\NeosVisibilityConstraints;
use Neos\Neos\Security\Authorization\ContentRepositoryAuthorizationService;

/**
 * Compares the source and the target language of the live site, as far as the current user may read it
 */
#[Flow\Scope('singleton')]
class TranslationScanner
{
    #[Flow\Inject]
    protected ContentRepositoryAuthorizationService $authorizationService;

    #[Flow\Inject]
    protected Context $securityContext;

    #[Flow\Inject]
    protected SiteRepository $siteRepository;

    #[Flow\Inject]
    protected Confirmations $confirmations;

    /**
     * The dimension space points that are translations of the source
     *
     * @return array<string,DimensionSpacePoint> by hash
     */
    public function targets(ContentRepository $contentRepository): array
    {
        $finder = $contentRepository->projectionState(TranslationFinder::class);
        $sourceLanguage = $finder->source->coordinates[$finder->languageDimension];
        $targets = [];
        foreach ($contentRepository->getVariationGraph()->getDimensionSpacePoints() as $dimensionSpacePoint) {
            $language = $dimensionSpacePoint->coordinates[$finder->languageDimension] ?? null;
            if ($language !== null && $language !== $sourceLanguage) {
                $targets[$dimensionSpacePoint->hash] = $dimensionSpacePoint;
            }
        }
        return $targets;
    }

    /**
     * All pages of the online sites, also those that are up to date, in the order of the node tree
     *
     * @return list<PageReport>
     */
    public function scanSites(ContentRepository $contentRepository, DimensionSpacePoint $target): array
    {
        $source = $this->sourceSubgraph($contentRepository);
        $sitesRoot = $source->findRootNodeByType(NodeTypeNameFactory::forSites());
        if ($sitesRoot === null) {
            return [];
        }
        $pages = [];
        foreach ($source->findChildNodes($sitesRoot->aggregateId, FindChildNodesFilter::create()) as $siteNode) {
            if ($siteNode->name === null || !$this->siteRepository->findOneByNodeName($siteNode->name->value)?->isOnline()) {
                continue;
            }
            $subtree = $source->findSubtree($siteNode->aggregateId, FindSubtreeFilter::create());
            if ($subtree !== null) {
                $this->collectPages($contentRepository, $subtree, [], true, $pages);
            }
        }
        return $this->compare($contentRepository, $target, $pages);
    }

    /**
     * One page, without the pages below it
     *
     * @return PageReport|null NULL if it cannot be shown, up to date pages are returned as well
     */
    public function scanPage(ContentRepository $contentRepository, DimensionSpacePoint $target, NodeAggregateId $documentId): ?PageReport
    {
        $source = $this->sourceSubgraph($contentRepository);
        $subtree = $source->findSubtree($documentId, FindSubtreeFilter::create());
        if ($subtree === null || !$this->isDocument($contentRepository, $subtree->node)) {
            return null;
        }
        $ancestors = [];
        $current = $source->findParentNode($documentId);
        while ($current !== null && $this->isDocument($contentRepository, $current) && !$current->classification->isRoot()) {
            array_unshift($ancestors, $current);
            $current = $source->findParentNode($current->aggregateId);
        }
        $pages = [];
        $this->collectPages($contentRepository, $subtree, $ancestors, false, $pages);
        return $this->compare($contentRepository, $target, $pages)[0] ?? null;
    }

    private function sourceSubgraph(ContentRepository $contentRepository): ContentSubgraphInterface
    {
        // hidden, deleted and protected nodes are left out, together with everything below them
        $constraints = $this->authorizationService
            ->getVisibilityConstraints($contentRepository->id, $this->securityContext->getRoles())
            ->merge(NeosVisibilityConstraints::excludeDisabled());
        // denies access if the user may not read the live workspace
        return $contentRepository->getContentGraph(WorkspaceName::forLive())
            ->getSubgraph($contentRepository->projectionState(TranslationFinder::class)->source, $constraints);
    }

    /**
     * @param list<Node> $ancestors
     * @param list<array{ancestors: list<Node>, nodes: list<Node>}> $pages the document is the first node of each page
     */
    private function collectPages(ContentRepository $contentRepository, Subtree $subtree, array $ancestors, bool $includeSubpages, array &$pages): void
    {
        $document = $subtree->node;
        $index = count($pages);
        $pages[$index] = ['ancestors' => $ancestors, 'nodes' => []];

        $queue = [$subtree];
        $documents = [];
        while ($queue !== []) {
            $current = array_shift($queue);
            $pages[$index]['nodes'][] = $current->node;
            $children = [];
            foreach ($current->children as $child) {
                if ($this->isDocument($contentRepository, $child->node)) {
                    $documents[] = $child;
                } else {
                    $children[] = $child;
                }
            }
            // depth first keeps the elements in the order of the page
            array_unshift($queue, ...$children);
        }
        if (!$includeSubpages) {
            return;
        }
        foreach ($documents as $child) {
            $this->collectPages($contentRepository, $child, [...$ancestors, $document], true, $pages);
        }
    }

    /**
     * @param list<array{ancestors: list<Node>, nodes: list<Node>}> $pages
     * @return list<PageReport> without pages whose translation is hidden, deleted or not readable
     */
    private function compare(ContentRepository $contentRepository, DimensionSpacePoint $target, array $pages): array
    {
        $ids = [];
        foreach ($pages as $page) {
            foreach ($page['nodes'] as $node) {
                $ids[] = $node->aggregateId->value;
            }
        }
        if ($ids === []) {
            return [];
        }
        // without constraints, as a hidden translation is not a missing one
        $translations = [];
        $subgraph = $contentRepository->getContentGraph(WorkspaceName::forLive())->getSubgraph($target, VisibilityConstraints::createEmpty());
        foreach ($subgraph->findNodesByIds(NodeAggregateIds::fromArray($ids)) as $node) {
            // a node of another language that shines through is not a translation
            if ($node->originDimensionSpacePoint->hash === $target->hash) {
                $translations[$node->aggregateId->value] = $node;
            }
        }

        $finder = $contentRepository->projectionState(TranslationFinder::class);
        $basis = $finder->findBasis($target->hash);
        $confirmed = $this->confirmations->findByTarget($contentRepository->id, $target->hash);
        $roles = $this->securityContext->getRoles();

        $reports = [];
        foreach ($pages as $page) {
            $document = $page['nodes'][0];
            $elements = [];
            $isMissing = !isset($translations[$document->aggregateId->value]);
            if ($isMissing) {
                $reports[] = new PageReport($document, $page['ancestors'], $target, true, []);
                continue;
            }
            foreach ($page['nodes'] as $index => $node) {
                $id = $node->aggregateId->value;
                $translation = $translations[$id] ?? null;
                if ($translation === null) {
                    if (StatusRules::ofNodeWithoutVariant(false, $node->classification->isTethered()) !== null) {
                        $elements[] = new ElementReport($node, true, []);
                    }
                    continue;
                }
                $permissions = $this->authorizationService->getNodePermissions($translation, $roles);
                if (!$permissions->read
                    || $translation->tags->contain(NeosSubtreeTag::disabled())
                    || $translation->tags->contain(NeosSubtreeTag::removed())
                ) {
                    if ($index === 0) {
                        continue 2;
                    }
                    continue;
                }
                $properties = $this->compareProperties($contentRepository, $node, $translation, $basis[$id] ?? [], $confirmed[$id] ?? []);
                if ($properties !== []) {
                    $elements[] = new ElementReport($node, false, $properties, $permissions->edit);
                }
            }
            $reports[] = new PageReport($document, $page['ancestors'], $target, false, $elements);
        }
        return $reports;
    }

    /**
     * @param array<string,string> $basis
     * @param array<string,string> $confirmed
     * @return list<PropertyReport> those that are not up to date
     */
    private function compareProperties(ContentRepository $contentRepository, Node $source, Node $translation, array $basis, array $confirmed): array
    {
        $nodeType = $contentRepository->getNodeTypeManager()->getNodeType($source->nodeTypeName);
        if ($nodeType === null) {
            return [];
        }
        $reports = [];
        foreach (TranslatableProperties::ofNodeType($nodeType->getFullConfiguration()) as $name) {
            $sourceValue = self::text($source, $name);
            $targetValue = self::text($translation, $name);
            $status = StatusRules::ofProperty($sourceValue, $targetValue, $basis[$name] ?? null, $confirmed[$name] ?? null);
            if ($status !== Status::UpToDate) {
                $reports[] = new PropertyReport($name, $status, $sourceValue, $basis[$name] ?? '', $targetValue);
            }
        }
        return $reports;
    }

    private static function text(Node $node, string $propertyName): string
    {
        $value = $node->getProperty($propertyName);
        return is_string($value) ? $value : '';
    }

    private function isDocument(ContentRepository $contentRepository, Node $node): bool
    {
        return $contentRepository->getNodeTypeManager()->getNodeType($node->nodeTypeName)
            ?->isOfType(NodeTypeNameFactory::NAME_DOCUMENT) ?? false;
    }
}
