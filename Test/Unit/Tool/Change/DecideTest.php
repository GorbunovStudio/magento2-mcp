<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Tool\Change;

use Magebit\Mcp\Api\StructuredToolResultInterface;
use Magebit\Mcp\Model\Auth\ApprovalMethod;
use Magebit\Mcp\Tool\Change\Decide;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Phrase;
use Magento\Framework\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class DecideTest extends ChangeToolTestCase
{
    private const CODE = 'the-code';

    protected function setUp(): void
    {
        parent::setUp();
        $this->rows[10] = $this->row();
        $this->resource->method('fetchByApprovalCode')->willReturnCallback(
            fn (string $code): ?array => $code === self::CODE ? $this->rows[10] : null
        );
        $this->resource->method('cancel')->willReturnCallback(function (int $id, string $now): void {
            if ($this->rows[$id]['applied_at'] === null) {
                $this->rows[$id]['cancelled_at'] = $now;
            }
        });
        $this->handler->method('getLockNames')->willReturn(['order_update_1']);
    }

    private function decide(string $decision, string $code = self::CODE): StructuredToolResultInterface
    {
        $tool = new Decide(
            $this->contextProvider,
            $this->applier(),
            $this->resource,
            $this->rowReader,
            $this->dateTime,
            $this->logger
        );
        $result = $tool->execute(['approval_code' => $code, 'decision' => $decision]);
        self::assertInstanceOf(StructuredToolResultInterface::class, $result);

        return $result;
    }

    private function assertDecision(string $status, string $message, string $decision): void
    {
        $data = $this->decide($decision)->getStructuredContent();
        self::assertSame($status, $data['status']);
        self::assertIsString($data['message']);
        self::assertStringContainsString($message, $data['message']);
    }

    public function testApplies(): void
    {
        $this->handler->method('snapshot')->willReturn(['email' => 'a@example.com']);
        $this->handler->expects(self::once())->method('apply');

        $result = $this->decide('apply');

        self::assertSame('applied', $result->getStructuredContent()['status']);
        self::assertSame(['change_id' => 10, 'entity_type' => 'order_email', 'entity_id' => 42], $result->getAuditSummary());
        self::assertSame([], $result->getMeta());
    }

    public function testCancels(): void
    {
        $this->handler->expects(self::never())->method('apply');

        $this->assertDecision('cancelled', 'Nothing was changed', 'cancel');
        self::assertSame(self::NOW, $this->rows[10]['cancelled_at']);
        $this->assertDecision('cancelled', 'Nothing was changed', 'apply');
    }

    public function testACancelAfterTheApplyReportsTheAppliedChange(): void
    {
        $this->rows[10] = $this->row(['applied_at' => self::NOW]);

        $this->assertDecision('applied', 'was applied', 'cancel');
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function states(): array
    {
        return [
            'pending' => [[], 'waiting'],
            'applied' => [['applied_at' => self::NOW], 'applied'],
            'cancelled' => [['cancelled_at' => self::NOW], 'cancelled'],
            'expired' => [['expires_at' => '2026-12-16 09:59:59'], 'expired'],
            'another user' => [['admin_user_id' => 6], 'refused'],
            'another client' => [['oauth_client_id' => 4], 'refused'],
            'saved for the chat' => [['approval_method' => 'chat'], 'refused'],
            'another user and applied' => [['admin_user_id' => 6, 'applied_at' => self::NOW], 'refused'],
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('states')]
    public function testReportsTheState(array $overrides, string $status): void
    {
        $this->rows[10] = $this->row($overrides);
        $this->handler->method('snapshot')->willReturn(['email' => 'a@example.com']);
        $this->handler->expects(self::never())->method('apply');

        self::assertSame($status, $this->decide('status')->getStructuredContent()['status']);
    }

    public function testAnotherUserCannotCancel(): void
    {
        $this->rows[10] = $this->row(['admin_user_id' => 6]);
        $this->resource->expects(self::never())->method('cancel');

        $this->assertDecision('refused', 'another Admin user', 'cancel');
    }

    public function testRefusesAChatConnection(): void
    {
        $this->method = ApprovalMethod::CHAT;

        self::assertSame('refused', $this->decide('apply')->getStructuredContent()['status']);
    }

    public function testNeedsTheChangeToolButNotItselfInTheToolSelection(): void
    {
        $this->handler->method('snapshot')->willReturn(['email' => 'a@example.com']);
        $this->scopes = ['order.update_email'];
        self::assertSame('waiting', $this->decide('status')->getStructuredContent()['status']);

        $this->scopes = ['order.get', 'change.decide'];
        self::assertSame('refused', $this->decide('status')->getStructuredContent()['status']);
    }

    public function testNamesALostPermission(): void
    {
        $this->deniedResources = ['Magento_Sales::actions_view'];

        $this->assertDecision('refused', 'Magento_Sales::actions_view', 'apply');
    }

    public function testAWrongCodeIsUnknown(): void
    {
        $result = $this->decide('apply', 'wrong');

        self::assertSame('unknown', $result->getStructuredContent()['status']);
        self::assertSame([], $result->getAuditSummary());
    }

    public function testChangedRecordsAreOutdated(): void
    {
        $this->handler->method('snapshot')->willReturn(['email' => 'other@example.com']);

        $this->assertDecision('outdated', 'changed since the preview', 'apply');
        $this->assertDecision('outdated', 'changed since the preview', 'status');
    }

    public function testADeletedRecordIsOutdated(): void
    {
        $this->handler->method('snapshot')
            ->willThrowException(new ValidationException(new Phrase('Customer not found.')));
        $this->handler->expects(self::never())->method('apply');

        $this->assertDecision('outdated', 'changed since the preview', 'status');
        $this->assertDecision('outdated', 'changed since the preview', 'apply');
    }

    public function testAnUndoIsOutdatedAfterAnotherUndo(): void
    {
        $this->rows[9] = $this->row(['change_id' => 9, 'applied_at' => self::NOW]);
        $this->rows[10] = $this->row(['reverts_change_id' => 9]);
        $this->handler->method('snapshot')->willReturn(['email' => 'a@example.com']);
        $this->resource->method('findAppliedRevertId')->with(9, 10)->willReturn(11);

        $this->assertDecision('outdated', 'already undone by change #11', 'status');
    }

    public function testAStatusCheckDuringTheApplyReportsTheAppliedChange(): void
    {
        $this->handler->method('snapshot')->willReturnCallback(function (): array {
            $this->rows[10]['applied_at'] = self::NOW;
            return ['email' => 'new@example.com'];
        });

        $this->assertDecision('applied', 'was applied', 'status');
    }

    public function testBusyRecordsCanBeRetried(): void
    {
        $this->lockManager = $this->createMock(LockManagerInterface::class);
        $this->lockManager->method('lock')->willReturn(false);

        $this->assertDecision('failed', 'busy', 'apply');
    }

    public function testGivesTheReasonsOfAMagentoRejection(): void
    {
        $this->handler->method('snapshot')->willReturn(['email' => 'a@example.com']);
        $exception = new InputException();
        $exception->addError(new Phrase('Invalid email.'));
        $exception->addError(new Phrase('Invalid name.'));
        $this->handler->method('apply')->willThrowException($exception);

        $this->assertDecision('failed', 'Invalid email. Invalid name.', 'apply');
    }

    public function testAnUnexpectedFailureIsLoggedAndGeneric(): void
    {
        $this->handler->method('snapshot')->willReturn(['email' => 'a@example.com']);
        $this->handler->method('apply')->willThrowException(new RuntimeException('SQL says no: secret'));
        $this->logger->expects(self::once())->method('error');

        $message = $this->decide('apply')->getStructuredContent()['message'];

        self::assertIsString($message);
        self::assertStringNotContainsString('SQL', $message);
        self::assertSame('waiting', $this->decide('status')->getStructuredContent()['status']);
    }
}
