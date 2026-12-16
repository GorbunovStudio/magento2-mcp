<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Tool\Change;

use Magebit\Mcp\Api\Data\TokenInterface;
use Magebit\Mcp\Exception\ChangeRefusedException;
use Magebit\Mcp\Exception\ForbiddenException;
use Magebit\Mcp\Model\Auth\AuthenticatedContext;
use Magebit\Mcp\Model\Change\ConnectionColumns;
use Magebit\Mcp\Model\Config\ModuleConfig;
use Magebit\Mcp\Model\Tool\WriteMode;
use Magebit\Mcp\Tool\Change\RevertPreview;
use PHPUnit\Framework\Attributes\DataProvider;

class RevertPreviewTest extends ChangeToolTestCase
{
    private const AFTER = '{"email":"new@example.com"}';

    protected function setUp(): void
    {
        parent::setUp();
        $this->rows[10] = $this->row(['applied_at' => '2026-12-16 09:50:00', 'after_json' => self::AFTER]);
    }

    private function tool(): RevertPreview
    {
        $connection = $this->createMock(ConnectionColumns::class);
        $connection->method('get')->willReturn([
            'admin_user_id' => 5, 'admin_username' => 'jdoe', 'oauth_client_id' => 3,
            'client_name' => 'Claude', 'token_id' => 7,
        ]);

        $moduleConfig = $this->createMock(ModuleConfig::class);
        $moduleConfig->method('getChangeLifetimeSeconds')->willReturn(900);

        return new RevertPreview(
            $this->contextProvider,
            $this->pool,
            $this->resource,
            $this->rowReader,
            $connection,
            $this->dateTime,
            $moduleConfig,
            $this->disabledTools
        );
    }

    public function testRefusedWhenTheOriginalPreviewToolWasTurnedOff(): void
    {
        $this->disabledTools->method('isDisabled')->willReturnCallback(
            fn (string $tool): bool => $tool === $this->rows[10]['tool']
        );
        $this->resource->expects(self::never())->method('insertRow');

        $this->expectException(ForbiddenException::class);
        $this->tool()->execute(['change_id' => 10]);
    }

    public function testMetadataAndContextualResources(): void
    {
        $tool = $this->tool();

        self::assertSame('change.revert_preview', $tool->getName());
        self::assertSame(WriteMode::READ, $tool->getWriteMode());
        self::assertSame(['Magento_Sales::actions_view'], $tool->getContextualAclResources(['change_id' => 10]));
        self::assertSame([], $tool->getContextualAclResources(['change_id' => 99]));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function refusals(): array
    {
        return [
            'pending' => [['applied_at' => null], 'not applied'],
            'a revert' => [['reverts_change_id' => 3], 'revert cannot be reverted'],
            'not reversible' => [['revert_refusal' => 'The change creates an account.'], 'creates an account'],
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('refusals')]
    public function testRefusesBeforeReadingAnyRecords(array $overrides, string $message): void
    {
        $this->rows[10] = $this->row($overrides + ['applied_at' => '2026-12-16 09:50:00', 'after_json' => self::AFTER]);
        $this->handler->expects(self::never())->method('snapshot');
        $this->resource->expects(self::never())->method('insertRow');

        $this->expectException(ChangeRefusedException::class);
        $this->expectExceptionMessage($message);
        $this->tool()->execute(['change_id' => 10]);
    }

    public function testRefusesUnknownChange(): void
    {
        $this->expectException(ChangeRefusedException::class);
        $this->tool()->execute(['change_id' => 99]);
    }

    public function testRefusesAnAlreadyRevertedChangeEvenWhenItsRecordsAreBack(): void
    {
        $this->resource->method('findAppliedRevertId')->willReturn(11);
        $this->handler->expects(self::never())->method('snapshot');

        $this->expectException(ChangeRefusedException::class);
        $this->expectExceptionMessage('already reverted by change #11');
        $this->tool()->execute(['change_id' => 10]);
    }

    public function testRefusesAChangeWhoseRecordsChangedSince(): void
    {
        $this->handler->method('snapshot')->willReturn(['email' => 'someone@example.com']);
        $this->resource->expects(self::never())->method('insertRow');

        $this->expectException(ChangeRefusedException::class);
        $this->expectExceptionMessage('records changed since');
        $this->tool()->execute(['change_id' => 10]);
    }

    public function testRefusesAnOriginalPreviewToolOutsideTheToolSelection(): void
    {
        $token = $this->createMock(TokenInterface::class);
        $token->method('getScopes')->willReturn(['change.apply', 'change.revert_preview']);
        $this->contextProvider->set(new AuthenticatedContext($token, $this->contextProvider->get()->adminUser));
        $this->handler->expects(self::never())->method('snapshot');

        $this->expectException(ForbiddenException::class);
        $this->tool()->execute(['change_id' => 10]);
    }

    public function testStoresARevertRowAndIgnoresAPendingRevert(): void
    {
        $this->handler->method('snapshot')->willReturn(['email' => 'new@example.com']);
        $this->resource->expects(self::once())->method('findAppliedRevertId')->with(10)->willReturn(null);
        $stored = [];
        $this->resource->method('insertRow')->willReturnCallback(static function (array $row) use (&$stored): int {
            $stored = $row;
            return 11;
        });

        $result = $this->tool()->execute(['change_id' => 10]);

        $data = json_decode($result->getContent()[0]['text'], true);
        self::assertSame(11, $data['change_id']);
        self::assertSame(10, $data['reverts_change_id']);
        self::assertFalse($data['reversible']);
        self::assertNotEmpty($data['revert_refusal']);
        self::assertSame('a@example.com', $data['changes'][0]['new']);
        self::assertSame('new@example.com', $data['changes'][0]['old']);
        self::assertSame('change.revert_preview', $stored['tool']);
        self::assertSame($this->rows[10]['payload_json'], $stored['payload_json']);
        self::assertSame(self::AFTER, $stored['before_json']);
        self::assertSame(10, $stored['reverts_change_id']);
        self::assertSame(
            ['Magento_Sales::actions_view', 'Magebit_Mcp::tool_change_revert_preview'],
            json_decode($stored['acl_resources_json'], true)
        );
        self::assertNotNull($stored['revert_refusal']);
        self::assertSame('2026-12-16 10:15:00', $stored['expires_at']);
    }
}
