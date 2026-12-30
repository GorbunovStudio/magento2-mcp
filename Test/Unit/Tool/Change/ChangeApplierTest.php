<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Tool\Change;

use Magebit\Mcp\Api\AppliedChangeResolverInterface;
use Magebit\Mcp\Api\ChangeHandlerInterface;
use Magebit\Mcp\Api\Data\ChangeActor;
use Magebit\Mcp\Exception\ChangeRefusedException;
use Magebit\Mcp\Model\Auth\ApprovalMethod;
use Magebit\Mcp\Model\Change\ChangeHandlerPool;
use Magebit\Mcp\Model\Change\ChangeRowReader;
use Magebit\Mcp\Model\Change\ChangeStatus;
use Magebit\Mcp\Model\ResourceModel\Change as ChangeResource;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\State\InputMismatchException;
use Magento\Framework\Phrase;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Framework\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class ChangeApplierTest extends ChangeToolTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->handler->method('getLockNames')->willReturn(['order_update_2', 'order_update_1']);
        $this->rows[10] = $this->row();
    }

    private function apply(int $changeId): void
    {
        $applier = $this->applier();
        $applier->assertAccess($this->contextProvider->get(), $this->rows[$changeId], ApprovalMethod::PAGE);
        $applier->apply($this->contextProvider->get(), $this->rows[$changeId]);
    }

    private function assertRefused(int $changeId = 10): void
    {
        try {
            $this->apply($changeId);
        } catch (ChangeRefusedException $e) {
            self::assertSame(ChangeStatus::REFUSED, $e->status);
            return;
        }
        self::fail('Expected a refusal.');
    }

    public function testRefusesAnotherTokenWithoutAClientBeforeTakingLocks(): void
    {
        $this->rows[10] = $this->row(['oauth_client_id' => null, 'token_id' => 8]);
        $this->lockManager->expects(self::never())->method('lock');

        $this->assertRefused();
    }

    public function testRevertRefusedWhenTheOriginalToolIsOutsideTheToolSelection(): void
    {
        $this->scopes = ['change.revert'];
        $this->rows[11] = $this->row(['change_id' => 11, 'tool' => 'change.revert', 'reverts_change_id' => 10]);

        $this->assertRefused(11);
    }

    public function testRefusesWhenTheChangeToolWasTurnedOffAfterThePreview(): void
    {
        $this->disabledTools->method('isDisabled')->willReturnCallback(
            static fn (string $tool): bool => $tool === 'order.update_email'
        );
        $this->handler->expects(self::never())->method('apply');

        $this->assertRefused();
    }

    public function testStoresTheChangesAsTheHandlerResolvesThemAfterTheApply(): void
    {
        $handler = $this->createMockForIntersectionOfInterfaces([
            ChangeHandlerInterface::class,
            AppliedChangeResolverInterface::class,
        ]);
        $handler->method('getLockNames')->willReturn([]);
        $handler->method('snapshot')->willReturnOnConsecutiveCalls(['email' => 'a@example.com'], ['id' => 77]);
        $handler->expects(self::once())->method('resolveChanges')
            ->with($this->rowReader->decode($this->rows[10]['diff_json']), ['id' => 77])
            ->willReturn([['record' => 'Customer 77', 'field' => 'email', 'old' => null, 'new' => 'x']]);
        /** @var ChangeHandlerInterface $handler */
        $this->pool = new ChangeHandlerPool(['order_email' => $handler]);
        $resolved = '[{"record":"Customer 77","field":"email","old":null,"new":"x"}]';
        $this->resource->expects(self::once())->method('markApplied')->with(10, '{"id":77}', self::NOW, $resolved);

        $this->apply(10);
    }

    public function testAppliesAndRecordsTheChange(): void
    {
        $this->handler->method('snapshot')->willReturnOnConsecutiveCalls(
            ['email' => 'a@example.com'],
            ['email' => 'new@example.com']
        );
        $this->handler->expects(self::once())->method('apply')->with(
            42,
            ['email' => 'new@example.com'],
            self::callback(static fn (ChangeActor $a): bool => $a->username === 'jdoe'
                && $a->clientName === 'Claude' && $a->revertsChangeId === null)
        );
        $this->resource->expects(self::once())->method('markApplied')
            ->with(10, '{"email":"new@example.com"}', self::NOW, $this->rows[10]['diff_json']);
        $this->db->expects(self::once())->method('beginTransaction');
        $this->db->expects(self::once())->method('commit');
        $unlocked = [];
        $this->lockManager->method('unlock')->willReturnCallback(
            static function (string $name) use (&$unlocked): bool {
                $unlocked[] = $name;
                return true;
            }
        );

        $this->apply(10);

        // Locks are taken in the handler's order and released in reverse.
        self::assertSame(['order_update_1', 'order_update_2'], $unlocked);
    }

    public function testAppliesWithARenewedTokenOfTheSameClient(): void
    {
        $this->rows[10] = $this->row(['token_id' => 1]);
        $this->handler->method('snapshot')->willReturn(['email' => 'a@example.com']);
        $this->handler->expects(self::once())->method('apply');

        $this->apply(10);
    }

    public function testRefusesARowAppliedWhileWaitingForTheLocks(): void
    {
        $this->resource = $this->createMock(ChangeResource::class);
        $this->resource->method('connection')->willReturn($this->db);
        $this->resource->method('fetch')->willReturnCallback(function (int $id, bool $forUpdate = false) {
            return $forUpdate ? $this->row(['applied_at' => self::NOW]) : $this->row();
        });
        $this->rowReader = new ChangeRowReader($this->resource);
        $this->handler->expects(self::never())->method('apply');
        $this->db->expects(self::once())->method('rollBack');

        $this->expectExceptionMessage('was applied');
        $this->apply(10);
    }

    /**
     * @return array<string, array{0: int}> Which expiry check, counted from the first, sees the expiry.
     */
    public static function expiryChecks(): array
    {
        return ['while waiting for the locks' => [2], 'while snapshot waits' => [3]];
    }

    #[DataProvider('expiryChecks')]
    public function testRefusesARowThatExpiresBeforeTheChange(int $expiredAtCheck): void
    {
        $checks = 0;
        $this->dateTime = $this->createMock(DateTime::class);
        $this->dateTime->method('gmtDate')->willReturnCallback(
            static function () use (&$checks, $expiredAtCheck): string {
                return ++$checks >= $expiredAtCheck ? '2026-12-16 10:15:01' : '2026-12-16 10:00:00';
            }
        );
        $this->handler->method('snapshot')->willReturn(['email' => 'a@example.com']);
        $this->handler->expects(self::never())->method('apply');
        $this->resource->expects(self::never())->method('markApplied');

        $this->expectExceptionMessage('expired');
        $this->apply(10);
    }

    public function testRollsBackAHandlerFailureAndReleasesTheLocks(): void
    {
        $this->handler->method('snapshot')->willReturn(['email' => 'a@example.com']);
        $this->handler->method('apply')->willThrowException(new RuntimeException('boom'));
        $this->db->expects(self::once())->method('rollBack');
        $this->db->expects(self::never())->method('commit');
        $this->resource->expects(self::never())->method('markApplied');
        $this->lockManager->expects(self::exactly(2))->method('unlock');

        $this->expectException(RuntimeException::class);
        $this->apply(10);
    }

    public function testRollsBackTheTransactionsAHandlerLeftOpen(): void
    {
        // A transaction of the caller is open already and must stay open.
        $this->transactionLevel = 1;
        $cause = new RuntimeException('boom');
        $this->handler->method('snapshot')->willReturn(['email' => 'a@example.com']);
        $this->handler->method('apply')->willReturnCallback(function () use ($cause): void {
            $this->db->beginTransaction();
            throw $cause;
        });

        try {
            $this->apply(10);
            self::fail('Expected a failure.');
        } catch (RuntimeException $e) {
            self::assertSame($cause, $e->getPrevious());
        }
        self::assertSame(1, $this->transactionLevel);
    }

    public function testAFailedRollbackIsLoggedAndKeepsTheOriginalError(): void
    {
        $this->rollbackFailure = new RuntimeException('connection lost');
        $cause = new RuntimeException('boom');
        $this->handler->method('snapshot')->willReturn(['email' => 'a@example.com']);
        $this->handler->method('apply')->willThrowException($cause);
        $this->lockManager->method('unlock')->willReturn(true);
        $this->logger->expects(self::once())->method('error');

        try {
            $this->apply(10);
            self::fail('Expected a failure.');
        } catch (RuntimeException $e) {
            self::assertSame($cause, $e->getPrevious());
        }
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function failedReleases(): array
    {
        return ['exception' => [true], 'reported as false' => [false]];
    }

    #[DataProvider('failedReleases')]
    public function testALockThatCannotBeReleasedDoesNotHideTheAppliedChange(bool $throws): void
    {
        $this->handler->method('snapshot')->willReturn(['email' => 'a@example.com']);
        $this->db->expects(self::once())->method('commit');
        $released = [];
        $this->lockManager->method('unlock')->willReturnCallback(static function (string $name) use (&$released, $throws): bool {
            if ($name === 'order_update_1') {
                return $throws ? throw new RuntimeException('no connection') : false;
            }
            $released[] = $name;
            return true;
        });
        $this->logger->expects(self::once())->method('error')
            ->with(self::anything(), self::callback(static fn (array $c): bool => $c['lock'] === 'order_update_1'));

        $this->apply(10);

        self::assertSame(['order_update_2'], $released);
    }

    /**
     * @return array<string, array{0: \Throwable}>
     */
    public static function passedThrough(): array
    {
        return [
            'validation' => [new ValidationException(new Phrase('Bad value.'))],
            'mismatch' => [new InputMismatchException(new Phrase('Email taken.'))],
            'already exists' => [new AlreadyExistsException(new Phrase('Customer exists.'))],
        ];
    }

    #[DataProvider('passedThrough')]
    public function testPassesMagentosMessageThrough(\Throwable $failure): void
    {
        $this->handler->method('snapshot')->willReturn(['email' => 'a@example.com']);
        $this->handler->method('apply')->willThrowException($failure);

        $this->expectException(ChangeRefusedException::class);
        $this->expectExceptionMessage($failure->getMessage());
        $this->apply(10);
    }

    public function testOtherFailuresBecomeGenericAndKeepTheCause(): void
    {
        $this->handler->method('snapshot')->willReturn(['email' => 'a@example.com']);
        $cause = new LocalizedException(new Phrase('SQL says no: secret'));
        $this->handler->method('apply')->willThrowException($cause);

        try {
            $this->apply(10);
            self::fail('Expected a failure.');
        } catch (\Throwable $e) {
            self::assertNotInstanceOf(LocalizedException::class, $e);
            self::assertSame($cause, $e->getPrevious());
        }
    }

    public function testRevertRestoresTheOriginalBeforeState(): void
    {
        $this->rows[10] = $this->row(['applied_at' => self::NOW, 'before_json' => '{"email":"orig@example.com"}']);
        $this->rows[11] = $this->row([
            'change_id' => 11,
            'tool' => 'change.revert',
            'reverts_change_id' => 10,
            'before_json' => '{"email":"new@example.com"}',
            'revert_refusal' => 'A revert cannot be reverted; preview the change again.',
        ]);
        $this->handler->method('snapshot')->willReturn(['email' => 'new@example.com']);
        $this->handler->expects(self::never())->method('apply');
        $this->handler->expects(self::once())->method('restore')->with(
            42,
            ['email' => 'orig@example.com'],
            ['email' => 'new@example.com'],
            self::callback(static fn (ChangeActor $a): bool => $a->revertsChangeId === 10)
        );

        $this->apply(11);
    }

    public function testRevertRefusedWhenAnotherRevertWasApplied(): void
    {
        $this->rows[10] = $this->row(['applied_at' => self::NOW]);
        $this->rows[11] = $this->row(['change_id' => 11, 'tool' => 'change.revert', 'reverts_change_id' => 10]);
        $this->resource->method('findAppliedRevertId')->willReturn(12);
        $this->handler->expects(self::never())->method('restore');

        $this->expectException(ChangeRefusedException::class);
        $this->expectExceptionMessage('already undone by change #12');
        $this->apply(11);
    }
}
