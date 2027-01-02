<?php

declare(strict_types=1);

namespace Kiltau\TranslationStatus\Tests\Functional\Fixtures;

use Neos\ContentRepository\Core\NodeType\NodeTypeManager;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepositoryRegistry\Factory\NodeTypeManager\NodeTypeManagerFactoryInterface;

/**
 * The node types of the test repository, independent of those of the installation
 */
class NodeTypeManagerFactory implements NodeTypeManagerFactoryInterface
{
    public const string TEXT = 'Kiltau.TranslationStatus:Test.Text';
    public const string BOX = 'Kiltau.TranslationStatus:Test.Box';

    public function build(ContentRepositoryId $contentRepositoryId, array $options): NodeTypeManager
    {
        $textField = ['inspector' => ['editor' => 'Neos.Neos/Inspector/Editors/TextFieldEditor']];
        return NodeTypeManager::createFromArrayConfiguration([
            'Neos.ContentRepository:Root' => [],
            'Neos.Neos:Sites' => ['superTypes' => ['Neos.ContentRepository:Root' => true]],
            'Neos.Neos:ContentCollection' => [],
            'Neos.Neos:Document' => [
                'properties' => ['title' => ['type' => 'string', 'ui' => $textField]],
                'childNodes' => ['main' => ['type' => 'Neos.Neos:ContentCollection']],
            ],
            'Neos.Neos:Site' => ['superTypes' => ['Neos.Neos:Document' => true]],
            self::TEXT => ['properties' => ['text' => ['type' => 'string', 'ui' => ['inlineEditable' => true]]]],
            self::BOX => [],
        ]);
    }
}
