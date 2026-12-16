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
use Magebit\Mcp\Api\Data\TokenInterface;
use Magebit\Mcp\Exception\ChangeRefusedException;
use Magebit\Mcp\Exception\ForbiddenException;
use Magebit\Mcp\Model\Auth\AuthenticatedContext;
use Magebit\Mcp\Model\Change\ChangeHandlerPool;
use Magebit\Mcp\Model\Change\ChangeRowReader;
use Magebit\Mcp\Model\ResourceModel\Change as ChangeResource;
use Magebit\Mcp\Model\Tool\WriteMode;
use Magebit\Mcp\Tool\Change\Apply;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\State\InputMismatchException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Phrase;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Framework\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;

class ApplyTest extends ChangeToolTestCase
{
    private MockObject&LockManagerInterface $lockManager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lockManager = $this->createMock(LockManagerInterface::class);
        $this->lockManager->method('lock')->willReturn(true);
        $this->handler->method('getLockNames')->willReturn(['order_update_2', 'order_update_1']);
        $this->rows[10] = $this->row();
    }

    private function tool(): Apply
    {
        return new Apply(
            $this->contextProvider,
            $this->pool,
            $this->resource,
            $this->rowReader,
            $this->lockManager,
            $this->dateTime,
            $this->disabledTools
        );
    }

    public function testMetadata(): void
    {
        $tool = $this->tool();

        self::assertSame('change.apply', $tool->getName());
        self::assertSame(WriteMode::WRITE, $tool->getWriteMode());
        self::assertTrue($tool->getConfirmationRequired());
        self::assertSame('Magebit_Mcp::tool_change_apply', $tool->getAclResource());
    }

    public function testContextualResourcesOfKnownUnknownAndMalformedIds(): void
    {
        self::assertSame(['Magento_Sales::actions_view'], $this->tool()->getContextualAclResources(['change_id' => 10]));
        self::assertSame([], $this->tool()->getContextualAclResources(['change_id' => 99]));
        self::assertSame([], $this->tool()->getContextualAclResources(['change_id' => 'x']));
        self::assertSame([], $this->tool()->getContextualAclResources([]));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: class-string<\Throwable>}>
     */
    public static function earlyRefusals(): array
    {
        return [
            'another user' => [['admin_user_id' => 6], ForbiddenException::class],
            'another client' => [['oauth_client_id' => 4], ForbiddenException::class],
            'another token without a client' => [['oauth_client_id' => null, 'token_id' => 8], ForbiddenException::class],
            'expired' => [['expires_at' => '2026-12-16 09:59:59'], ChangeRefusedException::class],
            'applied' => [['applied_at' => '2026-12-16 09:50:00'], ChangeRefusedException::class],
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     * @param class-string<\Throwable> $exception
     */
    #[DataProvider('earlyRefusals')]
    public function testRefusesBeforeTakingLocks(array $overrides, string $exception): void
    {
        $this->rows[10] = $this->row($overrides);
        $this->lockManager->expects(self::never())->method('lock');
        $this->handler->expects(self::never())->method('apply');

        $this->expectException($exception);
        $this->tool()->execute(['change_id' => 10]);
    }

    public function testRefusesUnknownChange(): void
    {
        $this->expectException(ChangeRefusedException::class);
        $this->tool()->execute(['change_id' => 99]);
    }

    public function testRefusesWhenThePreviewToolIsOutsideTheToolSelection(): void
    {
        $token = $this->createMock(TokenInterface::class);
        $token->method('getOAuthClientId')->willReturn(3);
        $token->method('getScopes')->willReturn(['change.apply']);
        $this->contextProvider->set(new AuthenticatedContext(
            $token,
            $this->contextProvider->get()->adminUser
        ));

        $this->expectException(ForbiddenException::class);
        $this->tool()->execute(['change_id' => 10]);
    }

    public function testRevertRefusedWhenTheOriginalPreviewToolIsOutsideTheToolSelection(): void
    {
        $token = $this->createMock(TokenInterface::class);
        $token->method('getOAuthClientId')->willReturn(3);
        $token->method('getScopes')->willReturn(['change.apply', 'change.revert_preview']);
        $this->contextProvider->set(new AuthenticatedContext(
            $token,
            $this->contextProvider->get()->adminUser
        ));
        $this->rows[11] = $this->row(['change_id' => 11, 'tool' => 'change.revert_preview', 'reverts_change_id' => 10]);

        $this->expectException(ForbiddenException::class);
        $this->tool()->execute(['change_id' => 11]);
    }

    public function testRefusesWhenThePreviewToolWasTurnedOffAfterThePreview(): void
    {
        $this->disabledTools->method('isDisabled')->willReturnCallback(
            static fn (string $tool): bool => $tool === 'support.order_email.preview'
        );
        $this->handler->expects(self::never())->method('apply');

        $this->expectException(ForbiddenException::class);
        $this->tool()->execute(['change_id' => 10]);
    }

    public function testRevertRefusedWhenTheOriginalPreviewToolWasTurnedOff(): void
    {
        $this->rows[11] = $this->row(['change_id' => 11, 'tool' => 'change.revert_preview', 'reverts_change_id' => 10]);
        $this->disabledTools->method('isDisabled')->willReturnCallback(
            fn (string $tool): bool => $tool === $this->rows[10]['tool']
        );
        $this->handler->expects(self::never())->method('restore');

        $this->expectException(ForbiddenException::class);
        $this->tool()->execute(['change_id' => 11]);
    }

    public function testStoresAndReturnsTheChangesAsTheHandlerResolvesThemAfterTheApply(): void
    {
        $handler = $this->createMockForIntersectionOfInterfaces([
            ChangeHandlerInterface::class,
            AppliedChangeResolverInterface::class,
        ]);
        $handler->method('getLockNames')->willReturn([]);
        $handler->method('snapshot')->willReturnOnConsecutiveCalls(['email' => 'a@example.com'], ['id' => 77]);
        $handler->expects(self::once())->method('resolveChanges')
            ->with(json_decode($this->rows[10]['diff_json'], true), ['id' => 77])
            ->willReturn([['record' => 'Customer 77', 'field' => 'email', 'old' => null, 'new' => 'x']]);
        $this->pool = new ChangeHandlerPool(['order_email' => $handler]);
        $resolved = '[{"record":"Customer 77","field":"email","old":null,"new":"x"}]';
        $this->resource->expects(self::once())->method('markApplied')->with(10, '{"id":77}', self::NOW, $resolved);

        $result = $this->tool()->execute(['change_id' => 10]);

        self::assertSame('Customer 77', json_decode($result->getContent()[0]['text'], true)['changes'][0]['record']);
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

        $result = $this->tool()->execute(['change_id' => 10]);

        $data = json_decode($result->getContent()[0]['text'], true);
        self::assertSame(10, $data['change_id']);
        self::assertTrue($data['reversible']);
        self::assertSame('new@example.com', $data['changes'][0]['new']);
        self::assertSame(['change_id' => 10, 'entity_type' => 'order_email', 'entity_id' => 42], $result->getAuditSummary());
        // Locks are taken in the handler's order and released in reverse.
        self::assertSame(['order_update_1', 'order_update_2'], $unlocked);
    }

    public function testAppliesWithARenewedTokenOfTheSameClient(): void
    {
        $this->rows[10] = $this->row(['token_id' => 1]);
        $this->handler->method('snapshot')->willReturn(['email' => 'a@example.com']);
        $this->handler->expects(self::once())->method('apply');

        $this->tool()->execute(['change_id' => 10]);
    }

    public function testRefusesAStaleSnapshotAndChangesNothing(): void
    {
        $this->handler->method('snapshot')->willReturn(['email' => 'other@example.com']);
        $this->handler->expects(self::never())->method('apply');
        $this->db->expects(self::once())->method('rollBack');

        $this->expectException(ChangeRefusedException::class);
        $this->expectExceptionMessage('changed since the preview');
        $this->tool()->execute(['change_id' => 10]);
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

        $this->expectExceptionMessage('already applied');
        $this->tool()->execute(['change_id' => 10]);
    }

    public function testRefusesARowDeletedWhileWaitingForTheLocks(): void
    {
        $this->resource = $this->createMock(ChangeResource::class);
        $this->resource->method('connection')->willReturn($this->db);
        $this->resource->method('fetch')->willReturnCallback(
            fn (int $id, bool $forUpdate = false): ?array => $forUpdate ? null : $this->row()
        );
        $this->rowReader = new ChangeRowReader($this->resource);

        $this->expectException(ChangeRefusedException::class);
        $this->tool()->execute(['change_id' => 10]);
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
        $this->tool()->execute(['change_id' => 10]);
    }

    public function testRefusesALockTimeoutAndLeavesTheRowPending(): void
    {
        $this->lockManager = $this->createMock(LockManagerInterface::class);
        $this->lockManager->method('lock')->willReturn(false);
        $this->db->expects(self::never())->method('beginTransaction');
        $this->resource->expects(self::never())->method('markApplied');

        $this->expectException(ChangeRefusedException::class);
        $this->expectExceptionMessage('busy');
        $this->tool()->execute(['change_id' => 10]);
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
        $this->tool()->execute(['change_id' => 10]);
    }

    public function testReturnsEveryReasonOfAnAggregateInputException(): void
    {
        $this->handler->method('snapshot')->willReturn(['email' => 'a@example.com']);
        $exception = new InputException();
        $exception->addError(new Phrase('Invalid email.'));
        $exception->addError(new Phrase('Invalid name.'));
        $this->handler->method('apply')->willThrowException($exception);

        try {
            $this->tool()->execute(['change_id' => 10]);
            self::fail('Expected a refusal.');
        } catch (ChangeRefusedException $e) {
            self::assertSame('Invalid email. Invalid name.', $e->getMessage());
        }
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
        $this->tool()->execute(['change_id' => 10]);
    }

    public function testOtherFailuresBecomeGenericAndKeepTheCause(): void
    {
        $this->handler->method('snapshot')->willReturn(['email' => 'a@example.com']);
        $cause = new LocalizedException(new Phrase('SQL says no: secret'));
        $this->handler->method('apply')->willThrowException($cause);

        try {
            $this->tool()->execute(['change_id' => 10]);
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
            'tool' => 'change.revert_preview',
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

        $result = $this->tool()->execute(['change_id' => 11]);

        $data = json_decode($result->getContent()[0]['text'], true);
        self::assertFalse($data['reversible']);
    }

    public function testRevertRefusedWhenAnotherRevertWasApplied(): void
    {
        $this->rows[10] = $this->row(['applied_at' => self::NOW]);
        $this->rows[11] = $this->row(['change_id' => 11, 'tool' => 'change.revert_preview', 'reverts_change_id' => 10]);
        $this->resource->method('findAppliedRevertId')->willReturn(12);
        $this->handler->expects(self::never())->method('restore');

        $this->expectException(ChangeRefusedException::class);
        $this->expectExceptionMessage('already reverted by change #12');
        $this->tool()->execute(['change_id' => 11]);
    }
}
