<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Tool\Change;

use Magebit\Mcp\Api\ChangeHandlerInterface;
use Magebit\Mcp\Api\Data\TokenInterface;
use Magebit\Mcp\Api\ToolResultInterface;
use Magebit\Mcp\Model\Auth\AuthenticatedContext;
use Magebit\Mcp\Model\Auth\AuthenticatedContextProvider;
use Magebit\Mcp\Model\Change\ChangeHandlerPool;
use Magebit\Mcp\Model\Change\ChangeRowReader;
use Magebit\Mcp\Model\Tool\DisabledTools;
use Magebit\Mcp\Model\ResourceModel\Change as ChangeResource;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\User\Model\User;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Shared fixtures of the change tool tests: the connection of the call, the stored rows and the clock.
 */
abstract class ChangeToolTestCase extends TestCase
{
    protected const NOW = '2026-12-16 10:00:00';

    protected AuthenticatedContextProvider $contextProvider;
    protected MockObject&TokenInterface $token;
    protected MockObject&ChangeResource $resource;
    protected MockObject&Mysql $db;
    protected MockObject&ChangeHandlerInterface $handler;
    protected MockObject&DateTime $dateTime;
    protected MockObject&DisabledTools $disabledTools;
    protected ChangeHandlerPool $pool;
    protected ChangeRowReader $rowReader;

    /** @var array<int, array<string, mixed>> */
    protected array $rows = [];

    protected function setUp(): void
    {
        $this->token = $this->createMock(TokenInterface::class);
        $this->token->method('getId')->willReturn(7);
        $this->token->method('getOAuthClientId')->willReturn(3);
        $this->token->method('getScopes')->willReturn(null);
        $user = $this->getMockBuilder(User::class)->disableOriginalConstructor()->getMock();
        $user->method('getId')->willReturn(5);
        $user->method('getUsername')->willReturn('jdoe');
        $this->contextProvider = new AuthenticatedContextProvider();
        $this->contextProvider->set(new AuthenticatedContext($this->token, $user));

        $this->disabledTools = $this->createMock(DisabledTools::class);
        $this->db = $this->createMock(Mysql::class);
        $this->resource = $this->createMock(ChangeResource::class);
        $this->resource->method('connection')->willReturn($this->db);
        $this->resource->method('fetch')->willReturnCallback(
            fn (int $id): ?array => $this->rows[$id] ?? null
        );
        $this->handler = $this->createMock(ChangeHandlerInterface::class);
        $this->pool = new ChangeHandlerPool(['order_email' => $this->handler]);
        $this->rowReader = new ChangeRowReader($this->resource);
        $this->dateTime = $this->createMock(DateTime::class);
        $this->dateTime->method('gmtTimestamp')->willReturn(strtotime(self::NOW . ' UTC'));
        $this->dateTime->method('gmtDate')->willReturnCallback(
            static fn (?string $format = null, mixed $input = null): string
                => $input === null ? self::NOW : gmdate('Y-m-d H:i:s', is_numeric($input) ? (int) $input : 0)
        );
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    protected function row(array $overrides = []): array
    {
        return $overrides + [
            'change_id' => 10,
            'admin_user_id' => 5,
            'admin_username' => 'jdoe',
            'oauth_client_id' => 3,
            'client_name' => 'Claude',
            'token_id' => 7,
            'tool' => 'support.order_email.preview',
            'entity_type' => 'order_email',
            'entity_id' => 42,
            'payload_json' => '{"email":"new@example.com"}',
            'diff_json' => '[{"record":"Order 1","field":"email","old":"a@example.com","new":"new@example.com"}]',
            'before_json' => '{"email":"a@example.com"}',
            'after_json' => null,
            'acl_resources_json' => '["Magento_Sales::actions_view"]',
            'revert_refusal' => null,
            'reverts_change_id' => null,
            'expires_at' => '2026-12-16 10:15:00',
            'applied_at' => null,
        ];
    }

    /**
     * The tool's JSON text, decoded.
     *
     * @param ToolResultInterface $result
     * @return array{change_id: int, reverts_change_id: int, reversible: bool, revert_refusal: string, changes: list<array<string, mixed>>}
     */
    protected function decodeResult(ToolResultInterface $result): array
    {
        $text = $result->getContent()[0]['text'] ?? '';
        self::assertIsString($text);
        /** @var array{change_id: int, reverts_change_id: int, reversible: bool, revert_refusal: string, changes: list<array<string, mixed>>} $data */
        $data = json_decode($text, true, 512, JSON_THROW_ON_ERROR);

        return $data;
    }
}
