<?php

declare(strict_types=1);

namespace Kiltau\TranslationStatus\Tests\Functional\Fixtures;

use Neos\ContentRepository\Core\CommandHandler\CommandInterface;
use Neos\ContentRepository\Core\Feature\NodeVariation\Command\CreateNodeVariant;
use Neos\ContentRepository\Core\Feature\Security\AuthProviderInterface;
use Neos\ContentRepository\Core\Feature\Security\Dto\Privilege;
use Neos\ContentRepository\Core\Feature\Security\Dto\UserId;
use Neos\ContentRepository\Core\Projection\ContentGraph\VisibilityConstraints;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;

/**
 * Grants everything, except creating the variants a test names
 */
#[Flow\Proxy(false)]
final class AuthProvider implements AuthProviderInterface
{
    /** @var list<string> node ids whose variant is denied */
    public static array $denied = [];

    public function getAuthenticatedUserId(): UserId
    {
        return UserId::forSystemUser();
    }

    public function getVisibilityConstraints(WorkspaceName $workspaceName): VisibilityConstraints
    {
        return VisibilityConstraints::createEmpty();
    }

    public function canReadNodesFromWorkspace(WorkspaceName $workspaceName): Privilege
    {
        return Privilege::granted('Reading is not restricted');
    }

    public function canExecuteCommand(CommandInterface $command): Privilege
    {
        if ($command instanceof CreateNodeVariant && in_array($command->nodeAggregateId->value, self::$denied, true)) {
            return Privilege::denied('Denial set up by the test');
        }
        return Privilege::granted('Not restricted by the test');
    }
}
