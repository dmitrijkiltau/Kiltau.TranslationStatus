<?php

declare(strict_types=1);

namespace Kiltau\TranslationStatus\Service;

use Kiltau\TranslationStatus\Domain\ElementReport;
use Kiltau\TranslationStatus\Domain\PageReport;
use Kiltau\TranslationStatus\Projection\TranslationFinder;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeVariation\Command\CreateNodeVariant;
use Neos\ContentRepository\Core\Feature\Security\Exception\AccessDenied;
use Neos\ContentRepository\Core\Feature\WorkspaceRebase\Command\RebaseWorkspace;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentSubgraphInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindSubtreeFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Subtree;
use Neos\ContentRepository\Core\Projection\ContentGraph\VisibilityConstraints;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateIds;
use Neos\ContentRepository\Core\SharedModel\Workspace\Workspace;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceStatus;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Log\ThrowableStorageInterface;
use Neos\Flow\Security\Context;
use Neos\Neos\Domain\Service\UserService;
use Neos\Neos\Domain\Service\WorkspaceService;
use Neos\Neos\Domain\SubtreeTagging\NeosSubtreeTag;
use Neos\Neos\Domain\SubtreeTagging\NeosVisibilityConstraints;
use Neos\Neos\Security\Authorization\ContentRepositoryAuthorizationService;

/**
 * Creates the translation of missing elements, as a copy of the source with the same node aggregate id. It only ever
 * writes to the personal workspace of the current user.
 */
#[Flow\Scope('singleton')]
class ElementAdder
{
    #[Flow\Inject]
    protected UserService $userService;

    #[Flow\Inject]
    protected WorkspaceService $workspaceService;

    #[Flow\Inject]
    protected ContentRepositoryAuthorizationService $authorizationService;

    #[Flow\Inject]
    protected Context $securityContext;

    #[Flow\Inject]
    protected ThrowableStorageInterface $throwableStorage;

    /**
     * The missing elements of the page that are in the workspace of the current user, but not published yet
     *
     * @return array<string,true> by node aggregate id
     */
    public function added(ContentRepository $contentRepository, PageReport $page): array
    {
        $ids = [];
        foreach ($page->elements as $element) {
            if ($element->isMissing) {
                $ids[] = $element->node->aggregateId->value;
            }
        }
        if ($ids === []) {
            return [];
        }
        $workspace = $this->workspace($contentRepository);
        // a workspace without changes can still lag behind live
        if ($workspace === null || !$workspace->hasPublishableChanges()) {
            return [];
        }
        $nodes = $contentRepository->getContentGraph($workspace->workspaceName)
            ->getSubgraph($page->target, NeosVisibilityConstraints::excludeRemoved())
            ->findNodesByIds(NodeAggregateIds::fromArray($ids));
        $added = [];
        foreach ($nodes as $node) {
            if ($node->originDimensionSpacePoint->hash === $page->target->hash) {
                $added[$node->aggregateId->value] = true;
            }
        }
        return $added;
    }

    /**
     * Adds a missing element of the page, and everything visible inside it. Properties are copied from the source, so
     * they count as untranslated afterwards.
     *
     * @return string "done", "denied", "outdated", "removed" or "failed"
     */
    public function add(ContentRepository $contentRepository, PageReport $page, string $nodeAggregateId): string
    {
        $element = self::addable($page, $nodeAggregateId);
        if ($element === null) {
            return 'denied';
        }
        $workspace = $this->workspace($contentRepository);
        if ($workspace === null) {
            return 'denied';
        }
        if ($workspace->status === WorkspaceStatus::OUTDATED && !$workspace->hasPublishableChanges()) {
            $contentRepository->handle(RebaseWorkspace::create($workspace->workspaceName));
        }

        $id = $element->node->aggregateId;
        $contentGraph = $contentRepository->getContentGraph($workspace->workspaceName);
        // hidden elements are left out, as their copies would not be hidden
        $source = $contentGraph->getSubgraph(
            $contentRepository->projectionState(TranslationFinder::class)->source,
            $this->authorizationService
                ->getVisibilityConstraints($contentRepository->id, $this->securityContext->getRoles())
                ->merge(NeosVisibilityConstraints::excludeDisabled())
        );
        $target = $contentGraph->getSubgraph($page->target, VisibilityConstraints::createEmpty());

        $existing = $target->findNodeById($id);
        if ($existing?->originDimensionSpacePoint->hash === $page->target->hash) {
            return $existing->tags->contain(NeosSubtreeTag::removed()) ? 'removed' : 'done';
        }
        $subtree = $source->findSubtree($id, FindSubtreeFilter::create());
        $parent = $source->findParentNode($id);
        if ($subtree === null || $parent === null || $target->findNodeById($parent->aggregateId) === null) {
            return 'outdated';
        }

        try {
            $this->createVariants($contentRepository, $workspace->workspaceName, $target, $page->target, $subtree);
        } catch (AccessDenied) {
            return 'denied';
        } catch (\Exception $exception) {
            $this->throwableStorage->logThrowable($exception);
            return 'failed';
        }
        return 'done';
    }

    private static function addable(PageReport $page, string $nodeAggregateId): ?ElementReport
    {
        foreach ($page->elements as $element) {
            if ($element->isAddable && $element->node->aggregateId->value === $nodeAggregateId) {
                return $element;
            }
        }
        return null;
    }

    /**
     * One command per node, parents first
     */
    private function createVariants(
        ContentRepository $contentRepository,
        WorkspaceName $workspaceName,
        ContentSubgraphInterface $target,
        DimensionSpacePoint $dimension,
        Subtree $subtree,
    ): void {
        $node = $subtree->node;
        // tethered nodes come with their parent
        if (!$node->classification->isTethered()
            && $target->findNodeById($node->aggregateId)?->originDimensionSpacePoint->hash !== $dimension->hash
        ) {
            $contentRepository->handle(CreateNodeVariant::create(
                $workspaceName,
                $node->aggregateId,
                $node->originDimensionSpacePoint,
                OriginDimensionSpacePoint::fromDimensionSpacePoint($dimension),
            ));
        }
        foreach ($subtree->children as $child) {
            $this->createVariants($contentRepository, $workspaceName, $target, $dimension, $child);
        }
    }

    /**
     * The personal workspace of the current user, NULL if nobody is logged in
     */
    private function workspace(ContentRepository $contentRepository): ?Workspace
    {
        $user = $this->userService->getCurrentUser();
        if ($user === null) {
            return null;
        }
        $this->workspaceService->createPersonalWorkspaceForUserIfMissing($contentRepository->id, $user);
        return $this->workspaceService->getPersonalWorkspaceForUser($contentRepository->id, $user->getId());
    }
}
