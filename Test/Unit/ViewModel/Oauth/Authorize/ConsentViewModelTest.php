<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\ViewModel\Oauth\Authorize;

use Magebit\Mcp\Api\ToolInterface;
use Magebit\Mcp\Api\ToolRegistryInterface;
use Magebit\Mcp\Helper\Acl\ToolResourceTree;
use Magebit\Mcp\Model\OAuth\Client;
use Magebit\Mcp\Model\OAuth\ToolGrantResolver;
use Magebit\Mcp\ViewModel\Oauth\Authorize\ConsentViewModel;
use Magento\Backend\Model\Auth;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\User\Model\ResourceModel\User\CollectionFactory;
use Magento\User\Model\User;
use PHPUnit\Framework\TestCase;

/**
 * The consent tree lists only tools the server serves, and shows a tool the role cannot be granted as not selectable.
 */
class ConsentViewModelTest extends TestCase
{
    public function testTreeLeavesOutTheToolsTheServerDoesNotServe(): void
    {
        $tree = $this->tree(served: ['Mod::whoami'], grantable: ['Mod::whoami']);

        self::assertSame(['Mod::whoami'], $this->leafIds($tree));
    }

    public function testGroupWithoutServedToolsIsLeftOut(): void
    {
        $tree = $this->tree(served: ['Mod::whoami'], grantable: ['Mod::whoami'], extraGroup: true);

        self::assertSame(['mcp_group_system'], array_column($tree, 'id'));
    }

    public function testToolWithoutTheUnderlyingPermissionStaysVisibleButNotSelectable(): void
    {
        $tree = $this->tree(served: ['Mod::whoami', 'Mod::config_get'], grantable: ['Mod::whoami']);

        /** @var array<string, array{state: array<string, bool>}> $leaves */
        $leaves = $this->leaves($tree);
        self::assertEmpty($leaves['Mod::whoami']['state']['disabled']);
        self::assertTrue($leaves['Mod::config_get']['state']['disabled']);
    }

    public function testGroupWithNoSelectableToolIsNotSelectable(): void
    {
        /** @var array<int, array{state: array<string, bool>}> $tree */
        $tree = $this->tree(served: ['Mod::config_get'], grantable: []);

        self::assertTrue($tree[0]['state']['disabled']);
    }

    /**
     * @param array<int, string> $served ACL ids of the served tools.
     * @param array<int, string> $grantable ACL ids the role may be granted.
     * @param bool $extraGroup Add a group whose only tool is not served.
     * @return array<int, array<string, mixed>>
     */
    private function tree(array $served, array $grantable, bool $extraGroup = false): array
    {
        $tools = [];
        foreach (['Mod::whoami', 'Mod::log_tail', 'Mod::config_get', 'Mod::hidden_only'] as $aclId) {
            $tool = $this->createMock(ToolInterface::class);
            $tool->method('getAclResource')->willReturn($aclId);
            $tool->method('getName')->willReturn($aclId);
            $tools[$aclId] = $tool;
        }
        $registry = $this->createMock(ToolRegistryInterface::class);
        $registry->method('all')->willReturn($tools);

        $leaf = static fn (string $id): array => ['id' => $id, 'text' => $id, 'state' => ['disabled' => false]];
        $groups = [[
            'id' => 'mcp_group_system',
            'text' => 'System',
            'state' => ['disabled' => false],
            'children' => [$leaf('Mod::whoami'), $leaf('Mod::log_tail'), $leaf('Mod::config_get')],
        ]];
        if ($extraGroup) {
            $groups[] = [
                'id' => 'mcp_group_hidden',
                'text' => 'Hidden',
                'state' => ['disabled' => false],
                'children' => [$leaf('Mod::hidden_only')],
            ];
        }
        $resourceTree = $this->createMock(ToolResourceTree::class);
        $resourceTree->method('build')->willReturn($groups);

        $grants = $this->createMock(ToolGrantResolver::class);
        $grants->method('isServed')->willReturnCallback(
            static fn (ToolInterface $tool): bool => in_array($tool->getAclResource(), $served, true)
        );
        $grants->method('isGrantable')->willReturnCallback(
            static fn (ToolInterface $tool): bool => in_array($tool->getAclResource(), $grantable, true)
        );

        $admin = $this->createMock(User::class);
        $admin->method('getId')->willReturn(42);
        $auth = $this->createMock(Auth::class);
        $auth->method('getUser')->willReturn($admin);

        $client = $this->createMock(Client::class);
        $client->method('getAllowedTools')->willReturn(['*']);

        $viewModel = new ConsentViewModel(
            $resourceTree,
            $registry,
            $auth,
            $this->createMock(Json::class),
            $this->createMock(CollectionFactory::class),
            $grants
        );
        return $viewModel->getTreeForRender($client);
    }

    /**
     * @param array<int, array<string, mixed>> $tree
     * @return array<string, array<string, mixed>>
     */
    private function leaves(array $tree): array
    {
        $leaves = [];
        foreach ($tree as $group) {
            $children = $group['children'] ?? [];
            self::assertIsArray($children);
            foreach ($children as $leaf) {
                self::assertIsArray($leaf);
                $id = $leaf['id'] ?? '';
                self::assertIsString($id);
                $leaves[$id] = $leaf;
            }
        }
        return $leaves;
    }

    /**
     * @param array<int, array<string, mixed>> $tree
     * @return array<int, string>
     */
    private function leafIds(array $tree): array
    {
        return array_keys($this->leaves($tree));
    }
}
