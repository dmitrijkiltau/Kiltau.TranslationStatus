<?php

declare(strict_types=1);

namespace Kiltau\TranslationStatus\Controller;

use Kiltau\TranslationStatus\Domain\PageReport;
use Kiltau\TranslationStatus\Domain\Status;
use Kiltau\TranslationStatus\Domain\StatusRules;
use Kiltau\TranslationStatus\Service\Confirmations;
use Kiltau\TranslationStatus\Service\ElementAdder;
use Kiltau\TranslationStatus\Service\Labels;
use Kiltau\TranslationStatus\Service\Presenter;
use Kiltau\TranslationStatus\Service\TranslationScanner;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Annotations as Flow;
use Neos\Fusion\View\FusionView;
use Neos\Neos\Controller\Module\AbstractModuleController;
use Neos\Neos\Domain\Service\UserService;
use Neos\Neos\FrontendRouting\SiteDetection\SiteDetectionResult;

/**
 * Shows which translations need attention. It writes confirmations, and missing elements into the personal
 * workspace of the current user, never into live.
 */
#[Flow\Scope('singleton')]
class TranslationStatusController extends AbstractModuleController
{
    protected $defaultViewObjectName = FusionView::class;

    #[Flow\Inject]
    protected ContentRepositoryRegistry $contentRepositoryRegistry;

    #[Flow\Inject]
    protected TranslationScanner $scanner;

    #[Flow\Inject]
    protected Presenter $presenter;

    #[Flow\Inject]
    protected Labels $labels;

    #[Flow\Inject]
    protected Confirmations $confirmations;

    #[Flow\Inject]
    protected UserService $userService;

    #[Flow\Inject]
    protected ElementAdder $elementAdder;

    public function indexAction(?string $status = null, ?string $dimension = null): void
    {
        $contentRepository = $this->contentRepository();
        $targets = $this->scanner->targets($contentRepository);
        $status = Status::tryFrom($status ?? '');
        $dimension = isset($targets[$dimension ?? '']) ? $dimension : null;

        $pages = [];
        foreach ($dimension === null ? $targets : [$targets[$dimension]] as $target) {
            array_push($pages, ...$this->scanner->scanSites($contentRepository, $target));
        }
        $open = array_filter($pages, static fn (PageReport $page) => !$page->isUpToDate());

        $statuses = [];
        foreach (Status::cases() as $case) {
            if ($case !== Status::UpToDate) {
                $statuses[] = [
                    'status' => $case->value,
                    'count' => count(array_filter($open, static fn (PageReport $page) => isset($page->counts()[$case->value]))),
                ];
            }
        }

        $this->view->assignMultiple([
            'pages' => $this->presenter->tree($contentRepository, $pages, $status, count($targets) > 1),
            'status' => $status?->value,
            'statuses' => $statuses,
            'openCount' => count($open),
            'upToDateCount' => count($pages) - count($open),
            'pageCount' => count($pages),
            'dimension' => $dimension,
            'languages' => array_map(
                fn (DimensionSpacePoint $target) => $this->labels->language($contentRepository, $target),
                $targets
            ),
        ]);
    }

    /**
     * The findings of one page, loaded by htmx when its row is opened
     */
    public function detailsAction(string $document, string $dimension): void
    {
        $contentRepository = $this->contentRepository();
        $page = $this->scanPage($contentRepository, $document, $dimension);
        $this->view->assignMultiple([
            'details' => $this->details($contentRepository, $page),
        ]);
    }

    /**
     * Adds a missing element, with everything inside it, to the translation in the personal workspace of the current
     * user. Loaded by htmx in place of the details.
     */
    public function addAction(string $document, string $dimension, string $node): void
    {
        $this->requirePost();
        $contentRepository = $this->contentRepository();
        $page = $this->scanPage($contentRepository, $document, $dimension);

        $this->view->assignMultiple([
            'result' => $this->elementAdder->add($contentRepository, $page, $node),
            'details' => $this->details($contentRepository, $page),
        ]);
    }

    /**
     * Marks one property, or everything on the page, as up to date. Loaded by htmx in place of the details.
     *
     * @param string $seen identifies the source texts the user was shown
     */
    public function confirmAction(string $document, string $dimension, string $seen, ?string $node = null, ?string $property = null): void
    {
        $this->requirePost();
        $contentRepository = $this->contentRepository();
        $page = $this->scanPage($contentRepository, $document, $dimension);
        // only what the user may edit is listed here
        $confirmable = $page->confirmable($node, $property);
        $userId = $this->userService->getCurrentUser()?->getId()->value;

        $result = match (true) {
            $userId === null || $confirmable === [] => 'denied',
            !hash_equals(PageReport::digest($confirmable), $seen) => 'changed',
            default => 'done',
        };
        if ($result === 'done') {
            foreach ($confirmable as $item) {
                $this->confirmations->confirm(
                    $contentRepository->id,
                    $item['nodeAggregateId'],
                    $dimension,
                    $item['property']->name,
                    StatusRules::hash($item['property']->source),
                    $userId,
                );
            }
            $page = $this->scanPage($contentRepository, $document, $dimension);
            // the counts of the filter have changed
            $this->response->setHttpHeader('HX-Trigger', 'translationConfirmed');
        }

        $this->view->assignMultiple([
            'result' => $result,
            'details' => $this->details($contentRepository, $page),
            'page' => $this->presenter->page($contentRepository, $page),
        ]);
    }

    /**
     * @return array<string,mixed>
     */
    private function details(ContentRepository $contentRepository, PageReport $page): array
    {
        return $this->presenter->details($contentRepository, $page, $this->elementAdder->added($contentRepository, $page));
    }

    /**
     * Flow protects only unsafe methods against CSRF
     */
    private function requirePost(): void
    {
        if ($this->request->getHttpRequest()->getMethod() !== 'POST') {
            $this->throwStatus(405);
        }
    }

    private function scanPage(ContentRepository $contentRepository, string $document, string $dimension): PageReport
    {
        $target = $this->scanner->targets($contentRepository)[$dimension] ?? null;
        $documentId = NodeAggregateId::tryFromString($document);
        $page = $target === null || $documentId === null
            ? null
            : $this->scanner->scanPage($contentRepository, $target, $documentId);
        if ($page === null) {
            $this->throwStatus(404);
        }
        return $page;
    }

    private function contentRepository(): ContentRepository
    {
        return $this->contentRepositoryRegistry->get(
            SiteDetectionResult::fromRequest($this->request->getHttpRequest())->contentRepositoryId
        );
    }
}
