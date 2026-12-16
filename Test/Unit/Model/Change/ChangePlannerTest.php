<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Model\Change;

use LogicException;
use Magebit\Mcp\Api\ChangeHandlerInterface;
use Magebit\Mcp\Api\ToolInterface;
use Magebit\Mcp\Model\Change\ChangeHandlerPool;
use Magebit\Mcp\Model\Change\ChangePlanner;
use Magebit\Mcp\Model\Change\ConnectionColumns;
use Magebit\Mcp\Model\Config\ModuleConfig;
use Magebit\Mcp\Model\ResourceModel\Change as ChangeResource;
use Magento\Framework\Phrase;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Framework\Validation\ValidationException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ChangePlannerTest extends TestCase
{
    private MockObject&ChangeHandlerInterface $handler;
    private MockObject&ChangeResource $resource;
    private MockObject&ToolInterface $tool;
    private ChangePlanner $planner;

    protected function setUp(): void
    {
        $this->handler = $this->createMock(ChangeHandlerInterface::class);
        $this->handler->method('getAclResources')->willReturn(['Magento_Sales::actions_view']);
        $this->resource = $this->createMock(ChangeResource::class);
        $this->tool = $this->createMock(ToolInterface::class);
        $this->tool->method('getName')->willReturn('support.order_email.preview');
        $this->tool->method('getAclResource')->willReturn('Budsies_Mcp::preview');
        $connection = $this->createMock(ConnectionColumns::class);
        $connection->method('get')->willReturn([
            'admin_user_id' => 5, 'admin_username' => 'jdoe', 'oauth_client_id' => null,
            'client_name' => null, 'token_id' => 7,
        ]);
        $dateTime = $this->createMock(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn(1000);
        $dateTime->method('gmtDate')->willReturnCallback(static fn (string $f, int $t): string => 'T' . $t);
        $moduleConfig = $this->createMock(ModuleConfig::class);
        $moduleConfig->method('getChangeLifetimeSeconds')->willReturn(600);
        $this->planner = new ChangePlanner(
            new ChangeHandlerPool(['order_email' => $this->handler]),
            $this->resource,
            $connection,
            $dateTime,
            $moduleConfig
        );
    }

    public function testStoresThePendingChangeFromOneSnapshot(): void
    {
        $diff = [['record' => 'Order 1', 'field' => 'email', 'old' => 'a', 'new' => 'b']];
        $this->handler->expects(self::once())->method('snapshot')->with(42, ['email' => 'b'])
            ->willReturn(['email' => 'a']);
        $this->handler->expects(self::once())->method('diff')->with(['email' => 'a'], ['email' => 'b'])
            ->willReturn($diff);
        $this->handler->expects(self::once())->method('getRevertRefusal')->with(['email' => 'a'], ['email' => 'b'])
            ->willReturn('No way back.');
        $this->resource->expects(self::once())->method('deleteExpiredPending')->with('T1000');
        $stored = [];
        $this->resource->method('insertRow')->willReturnCallback(static function (array $row) use (&$stored): int {
            $stored = $row;
            return 9;
        });

        $result = $this->planner->plan($this->tool, 'order_email', 42, ['email' => 'b']);

        self::assertSame([
            'change_id' => 9,
            'expires_at' => 'T1600',
            'reversible' => false,
            'revert_refusal' => 'No way back.',
            'changes' => $diff,
        ], $result);
        self::assertSame(5, $stored['admin_user_id']);
        self::assertNull($stored['oauth_client_id']);
        self::assertSame(7, $stored['token_id']);
        self::assertSame('support.order_email.preview', $stored['tool']);
        self::assertSame('order_email', $stored['entity_type']);
        self::assertSame(42, $stored['entity_id']);
        self::assertSame('{"email":"b"}', $stored['payload_json']);
        self::assertSame('{"email":"a"}', $stored['before_json']);
        self::assertSame(['Budsies_Mcp::preview', 'Magento_Sales::actions_view'], json_decode($stored['acl_resources_json'], true));
        self::assertSame('No way back.', $stored['revert_refusal']);
        self::assertSame('T1600', $stored['expires_at']);
    }

    public function testReturnsReversibleWithoutARefusal(): void
    {
        $this->handler->method('snapshot')->willReturn([]);
        $this->handler->method('diff')->willReturn([]);
        $this->handler->method('getRevertRefusal')->willReturn(null);
        $this->resource->method('insertRow')->willReturn(9);

        self::assertTrue($this->planner->plan($this->tool, 'order_email', 42, [])['reversible']);
    }

    public function testPassesAValidationExceptionOfTheDiffThroughAndStoresNothing(): void
    {
        $this->handler->method('snapshot')->willReturn([]);
        $this->handler->method('diff')->willThrowException(new ValidationException(new Phrase('Gone.')));
        $this->resource->expects(self::never())->method('insertRow');
        $this->resource->expects(self::never())->method('deleteExpiredPending');

        $this->expectException(ValidationException::class);
        $this->planner->plan($this->tool, 'order_email', 42, []);
    }

    public function testAnUnknownEntityTypeThrows(): void
    {
        $this->expectException(LogicException::class);
        $this->planner->plan($this->tool, 'nope', 1, []);
    }
}
