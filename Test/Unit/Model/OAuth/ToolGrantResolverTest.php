<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Model\OAuth;

use Magebit\Mcp\Api\ToolInterface;
use Magebit\Mcp\Api\ToolRegistryInterface;
use Magebit\Mcp\Api\UnderlyingAclAwareInterface;
use Magebit\Mcp\Model\Acl\AclChecker;
use Magebit\Mcp\Api\Data\OAuth\ClientInterface;
use Magebit\Mcp\Model\OAuth\ToolGrantResolver;
use Magebit\Mcp\Model\Tool\DisabledTools;
use Magebit\Mcp\Model\Tool\ToolAvailability;
use Magebit\Mcp\Model\Tool\WriteMode;
use Magento\User\Model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ToolGrantResolverTest extends TestCase
{
    public function testIntersectClientCapTickedAndAclRole(): void
    {
        $registry = $this->buildRegistry([
            'system.store.list' => [WriteMode::READ, 'Mod::store_list'],
            'catalog.product.get' => [WriteMode::READ, 'Mod::product_get'],
            'sales.order.cancel' => [WriteMode::WRITE, 'Mod::order_cancel'],
        ]);

        $admin = $this->createMock(User::class);
        $acl = $this->createMock(AclChecker::class);
        $acl->method('isAllowed')->willReturnMap([
            [$admin, 'Mod::store_list', true],
            [$admin, 'Mod::product_get', false],
            [$admin, 'Mod::order_cancel', true],
        ]);

        $resolver = $this->resolver($registry, $acl);

        $granted = $resolver->intersect(
            ['system.store.list', 'catalog.product.get', 'sales.order.cancel'],
            ['system.store.list', 'catalog.product.get'],
            $admin
        );

        // catalog.product.get is in client cap + ticked but admin's role denies it → dropped.
        self::assertSame(['system.store.list'], $granted);
    }

    public function testEmptyInputsProduceEmptyGrant(): void
    {
        $registry = $this->buildRegistry([
            'system.store.list' => [WriteMode::READ, 'Mod::store_list'],
        ]);
        $resolver = $this->resolver($registry, $this->createMock(AclChecker::class));
        $admin = $this->createMock(User::class);

        self::assertSame([], $resolver->intersect([], ['system.store.list'], $admin));
        self::assertSame([], $resolver->intersect(['system.store.list'], [], $admin));
    }

    public function testIssuedToolsOfAWildcardGrantAreEveryToolTheRoleAllows(): void
    {
        self::assertNull(ToolGrantResolver::toolNamesForIssue([ClientInterface::ALLOW_ALL_TOOLS_SENTINEL]));
    }

    public function testIssuedToolsOfALiteralGrantAreThatList(): void
    {
        self::assertSame(['system.store.list'], ToolGrantResolver::toolNamesForIssue(['system.store.list']));
    }

    /**
     * @return array<string, array{0: array<int, string>|null}>
     */
    public static function grantWithoutToolsProvider(): array
    {
        return ['no record' => [null], 'empty list' => [[]]];
    }

    /**
     * @param array<int, string>|null $granted
     * @return void
     */
    #[DataProvider('grantWithoutToolsProvider')]
    public function testAGrantWithoutToolsIsRefused(?array $granted): void
    {
        $this->expectException(\Magebit\Mcp\Exception\OAuthException::class);
        ToolGrantResolver::toolNamesForIssue($granted);
    }

    public function testIsWildcardDetectsSentinel(): void
    {
        self::assertTrue(ToolGrantResolver::isWildcard(['*']));
        self::assertFalse(ToolGrantResolver::isWildcard([]));
        self::assertFalse(ToolGrantResolver::isWildcard(['system.store.list']));
        self::assertFalse(ToolGrantResolver::isWildcard(['*', 'system.store.list']));
    }

    public function testWildcardClientCapExpandsToLiveRegistry(): void
    {
        $registry = $this->buildRegistry([
            'system.store.list' => [WriteMode::READ, 'Mod::store_list'],
            'catalog.product.get' => [WriteMode::READ, 'Mod::product_get'],
            'sales.order.cancel' => [WriteMode::WRITE, 'Mod::order_cancel'],
        ]);

        $admin = $this->createMock(User::class);
        $acl = $this->createMock(AclChecker::class);
        $acl->method('isAllowed')->willReturn(true);

        $resolver = $this->resolver($registry, $acl);

        $granted = $resolver->intersect(
            ['*'],
            ['system.store.list', 'catalog.product.get', 'sales.order.cancel'],
            $admin
        );

        self::assertSame(
            ['system.store.list', 'catalog.product.get', 'sales.order.cancel'],
            $granted
        );
    }

    public function testWildcardClientCapGrantsOnlyTickedTools(): void
    {
        $registry = $this->buildRegistry([
            'system.store.list' => [WriteMode::READ, 'Mod::store_list'],
            'catalog.product.get' => [WriteMode::READ, 'Mod::product_get'],
            'sales.order.cancel' => [WriteMode::WRITE, 'Mod::order_cancel'],
        ]);

        $admin = $this->createMock(User::class);
        $acl = $this->createMock(AclChecker::class);
        $acl->method('isAllowed')->willReturn(true);

        $resolver = $this->resolver($registry, $acl);

        // Admin only ticked one tool on the consent screen — wildcard cap doesn't
        // bypass the admin's narrowing.
        $granted = $resolver->intersect(['*'], ['catalog.product.get'], $admin);

        self::assertSame(['catalog.product.get'], $granted);
    }

    public function testWildcardClientCapStillEnforcesAdminAcl(): void
    {
        $registry = $this->buildRegistry([
            'system.store.list' => [WriteMode::READ, 'Mod::store_list'],
            'sales.order.cancel' => [WriteMode::WRITE, 'Mod::order_cancel'],
        ]);

        $admin = $this->createMock(User::class);
        $acl = $this->createMock(AclChecker::class);
        $acl->method('isAllowed')->willReturnMap([
            [$admin, 'Mod::store_list', true],
            [$admin, 'Mod::order_cancel', false],
        ]);

        $resolver = $this->resolver($registry, $acl);

        $granted = $resolver->intersect(
            ['*'],
            ['system.store.list', 'sales.order.cancel'],
            $admin
        );

        // Wildcard doesn't bypass admin role — sales.order.cancel still gets dropped.
        self::assertSame(['system.store.list'], $granted);
    }

    public function testHasWriteToolDetectsWriteMode(): void
    {
        $registry = $this->buildRegistry([
            'system.store.list' => [WriteMode::READ, 'Mod::store_list'],
            'sales.order.cancel' => [WriteMode::WRITE, 'Mod::order_cancel'],
        ]);
        $resolver = $this->resolver($registry, $this->createMock(AclChecker::class));

        self::assertFalse($resolver->hasWriteTool(['system.store.list']));
        self::assertTrue($resolver->hasWriteTool(['system.store.list', 'sales.order.cancel']));
        self::assertFalse($resolver->hasWriteTool([]));
    }

    public function testSummarizeScopeCombinesReadAndWrite(): void
    {
        $registry = $this->buildRegistry([
            'system.store.list' => [WriteMode::READ, 'Mod::store_list'],
            'sales.order.cancel' => [WriteMode::WRITE, 'Mod::order_cancel'],
        ]);
        $resolver = $this->resolver($registry, $this->createMock(AclChecker::class));

        self::assertSame('mcp:read', $resolver->summarizeScope(['system.store.list']));
        self::assertSame('mcp:write', $resolver->summarizeScope(['sales.order.cancel']));
        self::assertSame('mcp:read mcp:write', $resolver->summarizeScope(
            ['system.store.list', 'sales.order.cancel']
        ));
        self::assertSame('', $resolver->summarizeScope([]));
    }

    public function testDisabledToolIsNotGrantedEvenWhenTicked(): void
    {
        $registry = $this->buildRegistry([
            'system.whoami' => [WriteMode::READ, 'Mod::whoami'],
            'system.log.tail' => [WriteMode::READ, 'Mod::log_tail'],
        ]);
        $acl = $this->createMock(AclChecker::class);
        $acl->method('isAllowed')->willReturn(true);
        $resolver = $this->resolver($registry, $acl, disabled: ['system.log.tail']);

        self::assertSame(
            ['system.whoami'],
            $resolver->intersect(['*'], ['system.whoami', 'system.log.tail'], $this->createMock(User::class))
        );
    }

    public function testUnavailableToolIsNotGranted(): void
    {
        $registry = $this->buildRegistry([
            'system.whoami' => [WriteMode::READ, 'Mod::whoami'],
            'catalog.hyva.get' => [WriteMode::READ, 'Mod::hyva'],
        ]);
        $acl = $this->createMock(AclChecker::class);
        $acl->method('isAllowed')->willReturn(true);
        $resolver = $this->resolver($registry, $acl, unavailable: ['catalog.hyva.get']);

        self::assertSame(
            ['system.whoami'],
            $resolver->intersect(['*'], ['system.whoami', 'catalog.hyva.get'], $this->createMock(User::class))
        );
    }

    /**
     * A role that holds a tool's MCP resource but not its underlying Magento resource may not be granted the tool,
     * for a selection and for a client limited to that tool alike.
     *
     * @return array<string, array{array<int, string>}>
     */
    public static function clientCapProvider(): array
    {
        return ['wildcard client' => [['*']], 'client limited to the tool' => [['system.config.get']]];
    }

    /**
     * @param array<int, string> $clientCap
     * @return void
     */
    #[DataProvider('clientCapProvider')]
    public function testToolWithoutTheUnderlyingResourceIsNotGranted(array $clientCap): void
    {
        /** @var ToolInterface&UnderlyingAclAwareInterface&\PHPUnit\Framework\MockObject\MockObject $tool */
        $tool = $this->createMockForIntersectionOfInterfaces([ToolInterface::class, UnderlyingAclAwareInterface::class]);
        $tool->method('getName')->willReturn('system.config.get');
        $tool->method('getAclResource')->willReturn('Mod::config_get');
        $tool->method('getWriteMode')->willReturn(WriteMode::READ);
        $tool->method('getUnderlyingAclResource')->willReturn('Magento_Config::config');
        $registry = $this->createMock(ToolRegistryInterface::class);
        $registry->method('all')->willReturn(['system.config.get' => $tool]);

        $admin = $this->createMock(User::class);
        $acl = $this->createMock(AclChecker::class);
        $acl->method('isAllowed')->willReturnMap([
            [$admin, 'Mod::config_get', true],
            [$admin, 'Magento_Config::config', false],
        ]);
        $resolver = $this->resolver($registry, $acl);

        self::assertSame([], $resolver->intersect($clientCap, ['system.config.get'], $admin));
        self::assertFalse($resolver->isGrantable($tool, $admin));

        $acl = $this->createMock(AclChecker::class);
        $acl->method('isAllowed')->willReturn(true);
        $holder = $this->resolver($registry, $acl);
        self::assertSame(['system.config.get'], $holder->intersect($clientCap, ['system.config.get'], $admin));
    }

    /**
     * @return array<string, array{string, bool, array<int, string>, array<int, string>|null, string|null}>
     */
    public static function consentProvider(): array
    {
        return [
            'all tools, wildcard client, changes' => ['all', true, [], ['*'], 'mcp:read mcp:write'],
            'all tools, wildcard client, read only' => ['all', false, [], ['*'], 'mcp:read'],
            'all tools ignores ticks' => ['all', true, ['system.whoami'], ['*'], 'mcp:read mcp:write'],
            'selection, changes' => ['selected', true, ['system.whoami'], ['system.whoami'], 'mcp:read mcp:write'],
            'selection with a write tool, read only' => [
                'selected',
                false,
                ['system.whoami', 'sales.order.cancel'],
                ['system.whoami', 'sales.order.cancel'],
                'mcp:read',
            ],
            'empty selection' => ['selected', true, [], null, null],
        ];
    }

    /**
     * @param string $choice
     * @param bool $allowChanges
     * @param array<int, string> $ticked
     * @param array<int, string>|null $expectedTools
     * @param string|null $expectedScope
     * @return void
     */
    #[DataProvider('consentProvider')]
    public function testResolveConsentRecordsToolsAndChangesChoice(
        string $choice,
        bool $allowChanges,
        array $ticked,
        ?array $expectedTools,
        ?string $expectedScope
    ): void {
        $registry = $this->buildRegistry([
            'system.whoami' => [WriteMode::READ, 'Mod::whoami'],
            'sales.order.cancel' => [WriteMode::WRITE, 'Mod::order_cancel'],
        ]);
        $acl = $this->createMock(AclChecker::class);
        $acl->method('isAllowed')->willReturn(true);
        $resolver = $this->resolver($registry, $acl);

        $grant = $resolver->resolveConsent(['*'], $choice, $ticked, $allowChanges, $this->createMock(User::class));

        self::assertSame(
            $expectedTools === null ? null : ['tools' => $expectedTools, 'scope' => $expectedScope],
            $grant
        );
    }

    public function testAllToolsOfAClientLimitedToAListIsThatListWhereServedAndAllowed(): void
    {
        $registry = $this->buildRegistry([
            'system.whoami' => [WriteMode::READ, 'Mod::whoami'],
            'system.log.tail' => [WriteMode::READ, 'Mod::log_tail'],
            'sales.order.cancel' => [WriteMode::WRITE, 'Mod::order_cancel'],
        ]);
        $admin = $this->createMock(User::class);
        $acl = $this->createMock(AclChecker::class);
        $acl->method('isAllowed')->willReturnMap([
            [$admin, 'Mod::whoami', true],
            [$admin, 'Mod::log_tail', true],
            [$admin, 'Mod::order_cancel', false],
        ]);
        $resolver = $this->resolver($registry, $acl, disabled: ['system.log.tail']);

        self::assertSame(
            ['tools' => ['system.whoami'], 'scope' => 'mcp:read mcp:write'],
            $resolver->resolveConsent(
                ['system.whoami', 'system.log.tail', 'sales.order.cancel'],
                'all',
                [],
                true,
                $admin
            )
        );
    }

    /**
     * @param ToolRegistryInterface $registry
     * @param AclChecker $acl
     * @param array<int, string> $disabled
     * @param array<int, string> $unavailable
     * @return ToolGrantResolver
     */
    private function resolver(
        ToolRegistryInterface $registry,
        AclChecker $acl,
        array $disabled = [],
        array $unavailable = []
    ): ToolGrantResolver {
        $disabledTools = $this->createMock(DisabledTools::class);
        $disabledTools->method('isDisabled')->willReturnCallback(
            static fn (string $name): bool => in_array($name, $disabled, true)
        );
        $availability = $this->createMock(ToolAvailability::class);
        $availability->method('isAvailable')->willReturnCallback(
            static fn (ToolInterface $tool): bool => !in_array($tool->getName(), $unavailable, true)
        );
        return new ToolGrantResolver($registry, $acl, $disabledTools, $availability);
    }

    /**
     * @param array<string, array{0: WriteMode, 1: string}> $tools tool name → [write mode, ACL resource]
     */
    private function buildRegistry(array $tools): ToolRegistryInterface
    {
        $built = [];
        foreach ($tools as $name => [$mode, $aclResource]) {
            $tool = $this->createMock(ToolInterface::class);
            $tool->method('getName')->willReturn($name);
            $tool->method('getWriteMode')->willReturn($mode);
            $tool->method('getAclResource')->willReturn($aclResource);
            $built[$name] = $tool;
        }
        $registry = $this->createMock(ToolRegistryInterface::class);
        $registry->method('all')->willReturn($built);
        return $registry;
    }
}
