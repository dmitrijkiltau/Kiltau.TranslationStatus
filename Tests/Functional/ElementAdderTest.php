<?php

declare(strict_types=1);

namespace Kiltau\TranslationStatus\Tests\Functional;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use GuzzleHttp\Psr7\ServerRequest;
use Kiltau\TranslationStatus\Domain\PageReport;
use Kiltau\TranslationStatus\Projection\TranslationProjectionFactory;
use Kiltau\TranslationStatus\Service\ElementAdder;
use Kiltau\TranslationStatus\Service\TranslationScanner;
use Kiltau\TranslationStatus\Tests\Functional\Fixtures\AuthProvider;
use Kiltau\TranslationStatus\Tests\Functional\Fixtures\AuthProviderFactory;
use Kiltau\TranslationStatus\Tests\Functional\Fixtures\NodeTypeManagerFactory;
use Neos\ContentRepository\Core\CommandHandler\CommandInterface;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\Feature\NodeVariation\Command\CreateNodeVariant;
use Neos\ContentRepository\Core\Feature\RootNodeCreation\Command\CreateRootNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Command\TagSubtree;
use Neos\ContentRepository\Core\Feature\WorkspaceCreation\Command\CreateRootWorkspace;
use Neos\ContentRepository\Core\Feature\WorkspacePublication\Command\PublishWorkspace;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindChildNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\Projection\ContentGraph\VisibilityConstraints;
use Neos\ContentRepository\Core\Service\ContentRepositoryMaintainerFactory;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Node\NodeVariantSelectionStrategy;
use Neos\ContentRepository\Core\SharedModel\Workspace\ContentStreamId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Configuration\ConfigurationManager;
use Neos\Flow\Core\Booting\Scripts;
use Neos\Flow\Mvc\ActionRequest;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Flow\Security\Context;
use Neos\Flow\Tests\FunctionalTestCase;
use Neos\Flow\Utility\Algorithms;
use Neos\Neos\Domain\Model\User;
use Neos\Neos\Domain\Model\UserId;
use Neos\Neos\Domain\Repository\WorkspaceMetadataAndRoleRepository;
use Neos\Neos\Domain\Service\NodeTypeNameFactory;
use Neos\Neos\Domain\Service\UserService;
use Neos\Neos\Domain\Service\WorkspaceService;
use Neos\Neos\Domain\SubtreeTagging\NeosSubtreeTag;
use Neos\Neos\Domain\SubtreeTagging\SoftRemoval\SoftRemovalGarbageCollector;
use Neos\Neos\Security\Authorization\ContentRepositoryAuthorizationService;
use Neos\Utility\ObjectAccess;

/**
 * A content repository of its own in the testing database, with the languages "en" and "de". The live site and its
 * "main" collection exist in both, everything else a test creates.
 */
class ElementAdderTest extends FunctionalTestCase
{
    private ContentRepository $contentRepository;

    /** @var array<string,mixed> */
    private array $originalSettings;

    private UserService $originalUserService;

    private ElementAdder $adder;

    private NodeAggregateId $main;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $objectManager = self::$bootstrap->getObjectManager();
        // an aborted run leaves tables without a migration history, which the migrations fail on
        (new SchemaTool($objectManager->get(EntityManagerInterface::class)))->dropDatabase();
        // workspaces have owners and roles, and confirmations a table, that only the migrations create
        $settings = $objectManager->get(ConfigurationManager::class)
            ->getConfiguration(ConfigurationManager::CONFIGURATION_TYPE_SETTINGS, 'Neos.Flow');
        Scripts::executeCommand('neos.flow:doctrine:migrate', $settings, false);

        // The workspace service needs the garbage collector, for which Neos configures a clock of
        // neos/contentrepository-testsuite in tests. None of these tests collects garbage.
        $objectManager->setInstance(WorkspaceService::class, new WorkspaceService(
            $objectManager->get(ContentRepositoryRegistry::class),
            $objectManager->get(WorkspaceMetadataAndRoleRepository::class),
            $objectManager->get(UserService::class),
            $objectManager->get(ContentRepositoryAuthorizationService::class),
            $objectManager->get(Context::class),
            (new \ReflectionClass(SoftRemovalGarbageCollector::class))->newInstanceWithoutConstructor(),
            null,
        ));
    }

    protected function setUp(): void
    {
        parent::setUp();
        // authorization checks are off, but reading content still asks for the roles of the request
        $this->securityContext->setRequest(ActionRequest::fromHttpRequest(
            new ServerRequest('GET', 'http://localhost/')
        ));
        $registry = $this->objectManager->get(ContentRepositoryRegistry::class);
        $this->originalSettings = $this->objectManager->get(ConfigurationManager::class)
            ->getConfiguration(ConfigurationManager::CONFIGURATION_TYPE_SETTINGS, 'Neos.ContentRepositoryRegistry');
        $id = ContentRepositoryId::fromString('ts_test');
        $registry->injectSettings($this->settings($id));
        $registry->resetFactoryInstance($id);
        AuthProvider::$denied = [];

        $maintainer = $registry->buildService($id, new ContentRepositoryMaintainerFactory());
        $error = $maintainer->setUp() ?? $maintainer->prune();
        self::assertNull($error, $error?->getMessage() ?? '');
        $this->contentRepository = $registry->get($id);

        // pruning the repository leaves owners and roles of its workspaces behind
        $connection = $this->objectManager->get(Connection::class);
        foreach (['neos_neos_workspace_metadata', 'neos_neos_workspace_role'] as $table) {
            $connection->delete($table, ['content_repository_id' => $id->value]);
        }
        // a user that is not in the database is enough, the workspace only keeps the id
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(UserId::fromString(Algorithms::generateUUID()));
        $user->method('getLabel')->willReturn('Editor');
        $userService = $this->createStub(UserService::class);
        $userService->method('getCurrentUser')->willReturn($user);
        $this->originalUserService = $this->objectManager->get(UserService::class);
        $this->adder = $this->objectManager->get(ElementAdder::class);
        $this->inject($this->adder, 'userService', $userService);

        $this->createSite();
    }

    protected function tearDown(): void
    {
        $this->inject($this->adder, 'userService', $this->originalUserService);
        $registry = $this->objectManager->get(ContentRepositoryRegistry::class);
        $registry->injectSettings($this->originalSettings);
        $registry->resetFactoryInstance($this->contentRepository->id);
        AuthProvider::$denied = [];

        // Flow drops the whole database after each test if a "path" is set, which is meant for SQLite
        $persistenceManager = $this->objectManager->get(PersistenceManagerInterface::class);
        $settings = ObjectAccess::getProperty($persistenceManager, 'settings', true);
        $withoutPath = $settings;
        $withoutPath['backendOptions']['path'] = null;
        ObjectAccess::setProperty($persistenceManager, 'settings', $withoutPath, true);
        try {
            parent::tearDown();
        } finally {
            ObjectAccess::setProperty($persistenceManager, 'settings', $settings, true);
        }
    }

    public function testOnlyTheOutermostMissingElementCanBeAdded(): void
    {
        $this->createBlock();

        $addable = [];
        foreach ($this->page()->elements as $element) {
            self::assertTrue($element->isMissing);
            $addable[$element->node->aggregateId->value] = $element->isAddable;
        }
        $blocks = $this->page()->missingBlocks();
        self::assertCount(1, $blocks);
        self::assertSame(['column', 'headline'], self::ids($blocks[0]['inside']));
        self::assertSame(['missingElement' => 1], $this->page()->counts());

        self::assertSame(['box' => true, 'column' => false, 'headline' => false], $addable);
        self::assertSame('denied', $this->adder->add($this->contentRepository, $this->page(), 'headline'));
    }

    public function testListsWhatOnlyTheTranslationHas(): void
    {
        $this->createBlock();
        $this->create('eigene-box', NodeTypeManagerFactory::BOX, $this->main, language: 'de');
        $this->create('eigener-text', NodeTypeManagerFactory::TEXT, 'eigene-box', ['text' => 'Hallo'], 'de');

        $page = $this->page();

        self::assertCount(1, $page->translationOnly);
        self::assertSame(['eigene-box', 'eigener-text'], self::ids([$page->translationOnly[0]->node, ...$page->translationOnly[0]->inside]));
        self::assertSame(['missingElement' => 1], $page->counts());
    }

    public function testAnElementHiddenInTheSourceIsNotOnlyInTheTranslation(): void
    {
        $this->create('text', NodeTypeManagerFactory::TEXT, $this->main, ['text' => 'Hello']);
        $this->translate('text');
        $this->hide('text');

        self::assertSame([], $this->page()->translationOnly);
    }

    public function testAddsABlockWithEverythingInsideToTheWorkspaceOnly(): void
    {
        $this->createBlock();

        self::assertSame('done', $this->adder->add($this->contentRepository, $this->page(), 'box'));

        $workspace = $this->workspace();
        self::assertSame('Hello', $this->german($workspace, 'headline')?->getProperty('text'));
        self::assertSame(['column'], $this->germanChildren($workspace, 'box'));
        self::assertNull($this->german(WorkspaceName::forLive(), 'box'));
        self::assertSame(
            ['box' => true, 'column' => true, 'headline' => true],
            $this->adder->added($this->contentRepository, $this->page())
        );
        // a second click changes nothing
        self::assertSame('done', $this->adder->add($this->contentRepository, $this->page(), 'box'));
    }

    public function testAddedElementsAreUntranslatedOnceTheyArePublished(): void
    {
        $this->createBlock();
        $this->adder->add($this->contentRepository, $this->page(), 'box');

        $this->handle(PublishWorkspace::create($this->workspace()));
        $page = $this->page();

        self::assertSame(['untranslated' => 1], $page->counts());
        self::assertSame([], $this->adder->added($this->contentRepository, $page));
    }

    public function testKeepsTheOrderOfTheSource(): void
    {
        foreach (['first', 'second', 'third', 'fourth'] as $node) {
            $this->create($node, NodeTypeManagerFactory::TEXT, $this->main);
        }
        $this->translate('second');

        // not in the order of the page
        foreach (['fourth', 'first', 'third'] as $node) {
            self::assertSame('done', $this->adder->add($this->contentRepository, $this->page(), $node));
        }

        self::assertSame(['first', 'second', 'third', 'fourth'], $this->germanChildren($this->workspace(), $this->main->value));
    }

    public function testLeavesOutWhatIsHidden(): void
    {
        $this->createBlock();
        $this->hide('headline');

        self::assertSame('done', $this->adder->add($this->contentRepository, $this->page(), 'box'));

        self::assertNotNull($this->german($this->workspace(), 'column'));
        self::assertNull($this->german($this->workspace(), 'headline'));
    }

    public function testTellsWhenTheElementWasDeletedInTheWorkspace(): void
    {
        $this->createBlock();
        $this->adder->add($this->contentRepository, $this->page(), 'box');
        $this->handle(TagSubtree::create(
            $this->workspace(),
            NodeAggregateId::fromString('box'),
            $this->dimension('de'),
            NodeVariantSelectionStrategy::STRATEGY_ALL_SPECIALIZATIONS,
            NeosSubtreeTag::removed(),
        ));

        self::assertSame([], $this->adder->added($this->contentRepository, $this->page()));
        self::assertSame('removed', $this->adder->add($this->contentRepository, $this->page(), 'box'));
    }

    public function testDoesNotAddWhatAWorkspaceWithChangesDoesNotHaveYet(): void
    {
        $this->create('text', NodeTypeManagerFactory::TEXT, $this->main);
        $this->adder->add($this->contentRepository, $this->page(), 'text');
        $this->create('later', NodeTypeManagerFactory::TEXT, $this->main);

        self::assertSame('outdated', $this->adder->add($this->contentRepository, $this->page(), 'later'));
    }

    public function testRefusesWhatTheUserMayNotEdit(): void
    {
        $this->createBlock();
        AuthProvider::$denied = ['box'];

        self::assertSame('denied', $this->adder->add($this->contentRepository, $this->page(), 'box'));
    }

    /**
     * @param list<Node> $nodes
     * @return list<string>
     */
    private static function ids(array $nodes): array
    {
        return array_map(static fn (Node $node) => $node->aggregateId->value, $nodes);
    }

    /**
     * A box with a column and a text in it, in English
     */
    private function createBlock(): void
    {
        $this->create('box', NodeTypeManagerFactory::BOX, $this->main);
        $this->create('column', NodeTypeManagerFactory::BOX, 'box');
        $this->create('headline', NodeTypeManagerFactory::TEXT, 'column', ['text' => 'Hello']);
    }

    private function createSite(): void
    {
        $live = WorkspaceName::forLive();
        $sites = NodeAggregateId::fromString('sites');
        $this->handle(CreateRootWorkspace::create($live, ContentStreamId::create()));
        $this->handle(CreateRootNodeAggregateWithNode::create($live, $sites, NodeTypeNameFactory::forSites()));
        $this->handle(CreateNodeAggregateWithNode::create(
            $live,
            NodeAggregateId::fromString('site'),
            NodeTypeName::fromString('Neos.Neos:Site'),
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimension('en')),
            $sites,
        )->withNodeName(NodeName::fromString('site')));
        $this->translate('site');
        $main = $this->contentRepository->getContentGraph($live)
            ->getSubgraph($this->dimension('en'), VisibilityConstraints::createEmpty())
            ->findNodeByPath(NodeName::fromString('main'), NodeAggregateId::fromString('site'));
        self::assertNotNull($main);
        $this->main = $main->aggregateId;
    }

    /**
     * @param array<string,string> $values
     */
    private function create(
        string $node,
        string $nodeType,
        string|NodeAggregateId $parent,
        array $values = [],
        string $language = 'en',
    ): void {
        $this->handle(CreateNodeAggregateWithNode::create(
            WorkspaceName::forLive(),
            NodeAggregateId::fromString($node),
            NodeTypeName::fromString($nodeType),
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimension($language)),
            is_string($parent) ? NodeAggregateId::fromString($parent) : $parent,
            initialPropertyValues: PropertyValuesToWrite::fromArray($values),
        ));
    }

    private function translate(string $node): void
    {
        $this->handle(CreateNodeVariant::create(
            WorkspaceName::forLive(),
            NodeAggregateId::fromString($node),
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimension('en')),
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimension('de')),
        ));
    }

    private function hide(string $node): void
    {
        $this->handle(TagSubtree::create(
            WorkspaceName::forLive(),
            NodeAggregateId::fromString($node),
            $this->dimension('en'),
            NodeVariantSelectionStrategy::STRATEGY_ALL_SPECIALIZATIONS,
            NeosSubtreeTag::disabled(),
        ));
    }

    private function page(): PageReport
    {
        $page = $this->objectManager->get(TranslationScanner::class)
            ->scanPage($this->contentRepository, $this->dimension('de'), NodeAggregateId::fromString('site'));
        self::assertNotNull($page);
        return $page;
    }

    private function workspace(): WorkspaceName
    {
        foreach ($this->contentRepository->findWorkspaces() as $workspace) {
            if (!$workspace->workspaceName->isLive()) {
                return $workspace->workspaceName;
            }
        }
        self::fail('The user has no workspace');
    }

    private function german(WorkspaceName $workspaceName, string $node): ?Node
    {
        return $this->contentRepository->getContentGraph($workspaceName)
            ->getSubgraph($this->dimension('de'), VisibilityConstraints::createEmpty())
            ->findNodeById(NodeAggregateId::fromString($node));
    }

    /**
     * @return list<string>
     */
    private function germanChildren(WorkspaceName $workspaceName, string $parent): array
    {
        $children = $this->contentRepository->getContentGraph($workspaceName)
            ->getSubgraph($this->dimension('de'), VisibilityConstraints::createEmpty())
            ->findChildNodes(NodeAggregateId::fromString($parent), FindChildNodesFilter::create());
        $ids = [];
        foreach ($children as $child) {
            $ids[] = $child->aggregateId->value;
        }
        return $ids;
    }

    private function dimension(string $language): DimensionSpacePoint
    {
        return DimensionSpacePoint::fromArray(['language' => $language]);
    }

    private function handle(CommandInterface $command): void
    {
        $this->contentRepository->handle($command);
    }

    /**
     * @return array<string,mixed>
     */
    private function settings(ContentRepositoryId $id): array
    {
        $settings = $this->originalSettings;
        $repository = $settings['presets']['default'];
        // only the projection of this package takes part, so the tests run the same everywhere
        $repository['projections'] = [
            'Kiltau.TranslationStatus:TranslationProjection' => [
                'factoryObjectName' => TranslationProjectionFactory::class,
                'options' => ['languageDimension' => 'language', 'sourceLanguage' => 'en'],
            ],
        ];
        $repository['commandHooks'] = [];
        $repository['contentGraphProjection']['catchUpHooks'] = [];
        $repository['nodeTypeManager'] = ['factoryObjectName' => NodeTypeManagerFactory::class];
        $repository['authProvider'] = ['factoryObjectName' => AuthProviderFactory::class];
        $repository['contentDimensions'] = ['language' => ['values' => ['en' => [], 'de' => []]]];
        $settings['contentRepositories'] = [$id->value => $repository];
        return $settings;
    }
}
