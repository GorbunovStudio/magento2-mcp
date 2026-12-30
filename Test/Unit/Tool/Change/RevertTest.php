<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Tool\Change;

use Magebit\Mcp\Api\StructuredToolResultInterface;
use Magebit\Mcp\Exception\ChangeRefusedException;
use Magebit\Mcp\Model\Auth\ApprovalMethod;
use Magebit\Mcp\Tool\Change\Revert;
use PHPUnit\Framework\Attributes\DataProvider;

class RevertTest extends ChangeToolTestCase
{
    private const AFTER = '{"email":"new@example.com"}';

    protected function setUp(): void
    {
        parent::setUp();
        $this->rows[10] = $this->row(['applied_at' => '2026-12-16 09:50:00', 'after_json' => self::AFTER]);
        $this->handler->method('getRevertPreview')->willReturn($this->preview());
        $this->handler->method('getLockNames')->willReturn([]);
    }

    private function tool(): Revert
    {
        return new Revert($this->flow(), $this->contextProvider, $this->applier(), $this->resource, $this->rowReader);
    }

    public function testNeedsTheSharedPermissionAndThoseOfTheOriginalChange(): void
    {
        self::assertSame(
            ['Magebit_Mcp::tool_change_apply', 'Magento_Sales::actions_view'],
            $this->tool()->getContextualAclResources(['change_id' => 10])
        );
        self::assertSame(
            ['Magebit_Mcp::tool_change_apply'],
            $this->tool()->getContextualAclResources(['change_id' => 'x'])
        );
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function refusals(): array
    {
        return [
            'pending' => [['applied_at' => null], 'not applied'],
            'an undo' => [['reverts_change_id' => 3], 'undo cannot be undone'],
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
        $this->expectExceptionMessage('already undone by change #11');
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

    public function testRefusesAnOriginalToolOutsideTheToolSelection(): void
    {
        $this->scopes = ['change.revert'];
        $this->handler->expects(self::never())->method('snapshot');

        $this->expectException(ChangeRefusedException::class);
        $this->tool()->execute(['change_id' => 10]);
    }

    public function testRefusesAnOriginalToolThatWasTurnedOff(): void
    {
        $this->disabledTools->method('isDisabled')->willReturnCallback(
            fn (string $tool): bool => $tool === $this->rows[10]['tool']
        );

        $this->expectException(ChangeRefusedException::class);
        $this->tool()->execute(['change_id' => 10]);
    }

    public function testAsksForApprovalOnThePageAndIgnoresAPendingRevert(): void
    {
        $this->handler->method('snapshot')->willReturn(['email' => 'new@example.com']);
        $this->handler->expects(self::once())->method('getRevertPreview')
            ->with(['email' => 'a@example.com'], ['email' => 'new@example.com'], ['email' => 'new@example.com']);
        $this->resource->expects(self::once())->method('findAppliedRevertId')->with(10)->willReturn(null);
        $stored = [];
        $this->collectInsertedRow($stored, 11);

        $result = $this->tool()->execute(['change_id' => 10]);

        self::assertInstanceOf(StructuredToolResultInterface::class, $result);
        $data = $result->getStructuredContent();
        self::assertSame(11, $data['change_id']);
        self::assertSame('change_revert', $data['action']);
        self::assertFalse($data['can_undo']);
        self::assertSame('change.revert', $stored['tool']);
        self::assertSame($this->rows[10]['payload_json'], $stored['payload_json']);
        self::assertSame(self::AFTER, $stored['before_json']);
        self::assertSame(
            '[{"old":"new@example.com","new":"a@example.com","record":"Order 1","field":"email"}]',
            $stored['diff_json']
        );
        self::assertSame(10, $stored['reverts_change_id']);
        self::assertSame('["Magento_Sales::actions_view","Magebit_Mcp::tool_change_revert"]', $stored['acl_resources_json']);
        self::assertNotNull($stored['revert_refusal']);
    }

    public function testAppliesTheUndoApprovedInTheChatByItsOwnId(): void
    {
        $this->method = ApprovalMethod::CHAT;
        $this->rows[11] = $this->row([
            'change_id' => 11,
            'tool' => 'change.revert',
            'reverts_change_id' => 10,
            'arguments_json' => '{"change_id":10}',
            'before_json' => self::AFTER,
            'revert_refusal' => 'An undo cannot be undone.',
        ]);
        $this->handler->method('snapshot')->willReturn(['email' => 'new@example.com']);
        $this->handler->expects(self::once())->method('restore')->with(42, ['email' => 'a@example.com']);

        $result = $this->tool()->execute(['change_id' => 10, 'approved_change_id' => 11]);

        self::assertInstanceOf(StructuredToolResultInterface::class, $result);
        self::assertSame(
            ['status' => 'applied', 'change_id' => 11, 'can_undo' => false],
            $result->getStructuredContent()
        );
    }
}
