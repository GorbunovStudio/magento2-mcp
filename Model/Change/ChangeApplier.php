<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Change;

use JsonException;
use Magebit\Mcp\Api\AppliedChangeResolverInterface;
use Magebit\Mcp\Api\ChangeHandlerInterface;
use Magebit\Mcp\Api\Data\ChangeActor;
use Magebit\Mcp\Api\LoggerInterface;
use Magebit\Mcp\Exception\ChangeRefusedException;
use Magebit\Mcp\Model\Acl\AclChecker;
use Magebit\Mcp\Model\Auth\ApprovalMethod;
use Magebit\Mcp\Model\Auth\AuthenticatedContext;
use Magebit\Mcp\Model\ResourceModel\Change as ChangeResource;
use Magebit\Mcp\Model\Tool\DisabledTools;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\State\InputMismatchException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Phrase;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Framework\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Applies an approved pending change once, for the Admin user and the connection that requested it. Both approval
 * methods end here.
 */
class ChangeApplier
{
    private const LOCK_TIMEOUT = 30;
    private const ASK_AGAIN = 'Ask for the change again.';

    /**
     * @param ChangeHandlerPool $handlerPool
     * @param ChangeResource $resource
     * @param ChangeRowReader $rowReader
     * @param LockManagerInterface $lockManager
     * @param DateTime $dateTime
     * @param DisabledTools $disabledTools
     * @param AclChecker $aclChecker
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ChangeHandlerPool $handlerPool,
        private readonly ChangeResource $resource,
        private readonly ChangeRowReader $rowReader,
        private readonly LockManagerInterface $lockManager,
        private readonly DateTime $dateTime,
        private readonly DisabledTools $disabledTools,
        private readonly AclChecker $aclChecker,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Refuses a caller who may not know about the change or decide on it with this method.
     *
     * @param AuthenticatedContext $context
     * @param array $row
     * @phpstan-param array<string, mixed> $row
     * @param ApprovalMethod $method
     * @return void
     * @throws ChangeRefusedException
     */
    public function assertAccess(AuthenticatedContext $context, array $row, ApprovalMethod $method): void
    {
        if ($this->rowReader->intOrNull($row, 'admin_user_id') !== $context->getAdminUserId()) {
            throw new ChangeRefusedException(__('This change was requested by another Admin user.'));
        }
        $clientId = $this->rowReader->intOrNull($row, 'oauth_client_id');
        $sameConnection = $clientId !== null
            ? $clientId === $context->token->getOAuthClientId()
            : $this->rowReader->intOrNull($row, 'token_id') === $context->token->getId();
        if (!$sameConnection) {
            throw new ChangeRefusedException(__('This change was requested through another connection.'));
        }
        if ($context->token->getApprovalMethod() !== $method
            || $this->rowReader->stringOrNull($row, 'approval_method') !== $method->value
        ) {
            throw new ChangeRefusedException(
                __('This change was requested with another approval method. %1', self::ASK_AGAIN)
            );
        }
        $tools = [$this->rowReader->string($row, 'tool')];
        $originalId = $this->rowReader->intOrNull($row, 'reverts_change_id');
        $original = $originalId === null ? null : $this->resource->fetch($originalId);
        if ($original !== null) {
            $tools[] = $this->rowReader->string($original, 'tool');
        }
        foreach ($tools as $tool) {
            $this->assertToolOffered($context, $tool);
        }
    }

    /**
     * @param AuthenticatedContext $context
     * @param string $tool
     * @return void
     * @throws ChangeRefusedException
     */
    public function assertToolOffered(AuthenticatedContext $context, string $tool): void
    {
        $scopes = $context->token->getScopes();
        if ($this->disabledTools->isDisabled($tool) || ($scopes !== null && !in_array($tool, $scopes, true))) {
            throw new ChangeRefusedException(__('This connection does not offer the tool that made the change.'));
        }
    }

    /**
     * Refuses a change that can no longer be approved: cancelled, applied, expired, or without the permissions it
     * needs under the user's current role.
     *
     * @param AuthenticatedContext $context
     * @param array $row
     * @phpstan-param array<string, mixed> $row
     * @return void
     * @throws ChangeRefusedException
     */
    public function assertCanApprove(AuthenticatedContext $context, array $row): void
    {
        $this->assertPending($row);
        foreach ($this->rowReader->rowAclResources($row) as $resource) {
            if (!$this->aclChecker->isAllowed($context->adminUser, $resource)) {
                throw new ChangeRefusedException(
                    __('Your Admin role no longer has a permission this change needs: %1.', $resource)
                );
            }
        }
    }

    /**
     * Refuses a pending change that an approval would find outdated. Nothing stays locked, so `apply()` checks again.
     *
     * @param array $row
     * @phpstan-param array<string, mixed> $row
     * @return void
     * @throws ChangeRefusedException
     * @throws JsonException
     */
    public function assertCurrent(array $row): void
    {
        $handler = $this->handlerPool->get($this->rowReader->string($row, 'entity_type'));
        $payload = $this->rowReader->decode($row['payload_json'] ?? null);
        try {
            $this->original($row, false);
            $this->assertUnchanged($row, $handler, $this->rowReader->int($row, 'entity_id'), $payload);
        } catch (ChangeRefusedException $e) {
            // The snapshot waits for an approval that is still running, and that approval changes the records itself.
            $this->assertPending($this->resource->fetch($this->rowReader->int($row, 'change_id')) ?? $row);
            throw $e;
        }
    }

    /**
     * @param AuthenticatedContext $context
     * @param array $row The pending change; read again under its locks.
     * @phpstan-param array<string, mixed> $row
     * @param ApprovalMethod $method
     * @return void
     * @throws ChangeRefusedException
     * @throws RuntimeException When the change fails for a reason that is not the user's to fix.
     */
    public function apply(AuthenticatedContext $context, array $row, ApprovalMethod $method): void
    {
        $this->assertAccess($context, $row, $method);
        $this->assertCanApprove($context, $row);
        $handler = $this->handlerPool->get($this->rowReader->string($row, 'entity_type'));
        $entityId = $this->rowReader->int($row, 'entity_id');
        $payload = $this->rowReader->decode($row['payload_json'] ?? null);

        $acquired = [];
        try {
            foreach ($handler->getLockNames($entityId, $payload) as $lockName) {
                if (!$this->lockManager->lock($lockName, self::LOCK_TIMEOUT)) {
                    throw new ChangeRefusedException(
                        __('The records are busy. Nothing was changed. Try again in a moment.'),
                        ChangeStatus::FAILED
                    );
                }
                $acquired[] = $lockName;
            }
            $this->applyInTransaction($this->rowReader->int($row, 'change_id'), $handler, $entityId, $payload);
        } finally {
            foreach (array_reverse($acquired) as $lockName) {
                $this->release($lockName);
            }
        }
    }

    /**
     * @param int $changeId
     * @param ChangeHandlerInterface $handler
     * @param int $entityId
     * @param array $payload
     * @phpstan-param array<string, mixed> $payload
     * @return void
     * @throws ChangeRefusedException
     * @throws RuntimeException
     */
    private function applyInTransaction(
        int $changeId,
        ChangeHandlerInterface $handler,
        int $entityId,
        array $payload
    ): void {
        $connection = $this->resource->connection();
        $level = $connection->getTransactionLevel();
        try {
            $connection->beginTransaction();
            $row = $this->resource->fetch($changeId, true);
            if ($row === null) {
                throw new ChangeRefusedException(
                    __('This change no longer exists. %1', self::ASK_AGAIN),
                    ChangeStatus::UNKNOWN
                );
            }
            $this->assertPending($row);
            $original = $this->original($row, true);
            $this->assertUnchanged($row, $handler, $entityId, $payload);
            $this->assertNotExpired($row);

            $actor = new ChangeActor(
                $this->rowReader->string($row, 'admin_username'),
                $this->rowReader->stringOrNull($row, 'client_name'),
                $original === null ? null : $this->rowReader->int($original, 'change_id')
            );
            if ($original === null) {
                $handler->apply($entityId, $payload, $actor);
            } else {
                $handler->restore($entityId, $this->rowReader->decode($original['before_json']), $payload, $actor);
            }
            $after = $handler->snapshot($entityId, $payload);
            /** @var list<array<string, mixed>> $changes */
            $changes = array_values($this->rowReader->decode($row['diff_json']));
            if ($handler instanceof AppliedChangeResolverInterface) {
                $changes = $handler->resolveChanges($changes, $after);
            }
            $this->resource->markApplied(
                $changeId,
                json_encode($after, JSON_THROW_ON_ERROR),
                $this->dateTime->gmtDate('Y-m-d H:i:s'),
                json_encode($changes, JSON_THROW_ON_ERROR)
            );
            $connection->commit();
        } catch (Throwable $e) {
            $this->rollBackTo($level);
            throw $this->mapFailure($e);
        }
    }

    /**
     * Ends every transaction opened since, also those a handler left open. A failure here never replaces the original
     * error.
     *
     * @param int $level
     * @return void
     */
    private function rollBackTo(int $level): void
    {
        $connection = $this->resource->connection();
        try {
            while ($connection->getTransactionLevel() > $level) {
                $connection->rollBack();
            }
        } catch (Throwable $e) {
            $this->logger->error('MCP change rollback failed.', ['exception' => $e]);
        }
    }

    /**
     * @param string $lockName
     * @return void
     */
    private function release(string $lockName): void
    {
        try {
            $this->lockManager->unlock($lockName);
        } catch (Throwable $e) {
            $this->logger->error('MCP change lock release failed.', ['lock' => $lockName, 'exception' => $e]);
        }
    }

    /**
     * @param array $row
     * @phpstan-param array<string, mixed> $row
     * @return void
     * @throws ChangeRefusedException
     */
    private function assertPending(array $row): void
    {
        if ($this->rowReader->stringOrNull($row, 'applied_at') !== null) {
            throw new ChangeRefusedException(__('This change was applied.'), ChangeStatus::APPLIED);
        }
        if ($this->rowReader->stringOrNull($row, 'cancelled_at') !== null) {
            throw new ChangeRefusedException(
                __('This change was cancelled. Nothing was changed.'),
                ChangeStatus::CANCELLED
            );
        }
        $this->assertNotExpired($row);
    }

    /**
     * @param array $row
     * @phpstan-param array<string, mixed> $row
     * @return void
     * @throws ChangeRefusedException
     */
    private function assertNotExpired(array $row): void
    {
        if ($this->rowReader->string($row, 'expires_at') <= $this->dateTime->gmtDate('Y-m-d H:i:s')) {
            throw new ChangeRefusedException(
                __('This preview expired. Nothing was changed. %1', self::ASK_AGAIN),
                ChangeStatus::EXPIRED
            );
        }
    }

    /**
     * @param array $row
     * @phpstan-param array<string, mixed> $row
     * @param ChangeHandlerInterface $handler
     * @param int $entityId
     * @param array $payload
     * @phpstan-param array<string, mixed> $payload
     * @return void
     * @throws ChangeRefusedException
     * @throws JsonException
     */
    private function assertUnchanged(
        array $row,
        ChangeHandlerInterface $handler,
        int $entityId,
        array $payload
    ): void {
        try {
            $snapshot = $this->normalize($handler->snapshot($entityId, $payload));
        } catch (ValidationException) {
            // The record was deleted since the preview.
            $snapshot = null;
        }
        if ($snapshot !== $this->rowReader->decode($row['before_json'] ?? null)) {
            throw new ChangeRefusedException(
                __('The records changed since the preview. Nothing was changed. %1', self::ASK_AGAIN),
                ChangeStatus::OUTDATED
            );
        }
    }

    /**
     * For a revert row, reads the original row and refuses when another applied revert links to it.
     *
     * @param array $row
     * @phpstan-param array<string, mixed> $row
     * @param bool $forUpdate
     * @return array|null The original row.
     * @phpstan-return array<string, mixed>|null
     * @throws ChangeRefusedException
     */
    private function original(array $row, bool $forUpdate): ?array
    {
        $originalId = $this->rowReader->intOrNull($row, 'reverts_change_id');
        if ($originalId === null) {
            return null;
        }
        $original = $this->resource->fetch($originalId, $forUpdate);
        if ($original === null) {
            throw new ChangeRefusedException(__('The change to undo no longer exists.'), ChangeStatus::OUTDATED);
        }
        $revertId = $this->resource->findAppliedRevertId($originalId, $this->rowReader->int($row, 'change_id'));
        if ($revertId !== null) {
            throw new ChangeRefusedException(
                __('Change #%1 was already undone by change #%2.', $originalId, $revertId),
                ChangeStatus::OUTDATED
            );
        }

        return $original;
    }

    /**
     * Maps a failure as the Admin Edit Email action does: Magento's validation reasons reach the client, anything
     * else becomes a generic failure that the caller logs.
     *
     * @param Throwable $e
     * @return ChangeRefusedException|RuntimeException
     */
    private function mapFailure(Throwable $e): ChangeRefusedException|RuntimeException
    {
        if (($e instanceof InputException || $e instanceof ValidationException) && !$e->getPrevious()) {
            $messages = array_map(
                static fn (LocalizedException $error): string => $error->getMessage(),
                $e->getErrors()
            );

            return $this->rejected($messages ? implode(' ', $messages) : $e->getMessage());
        }
        if (($e instanceof InputMismatchException || $e instanceof AlreadyExistsException) && !$e->getPrevious()) {
            return $this->rejected($e->getMessage());
        }
        if ($e instanceof ChangeRefusedException) {
            return $e;
        }

        return new RuntimeException('Applying the change failed.', 0, $e);
    }

    /**
     * @param string $message
     * @return ChangeRefusedException
     */
    private function rejected(string $message): ChangeRefusedException
    {
        return new ChangeRefusedException(new Phrase($message), ChangeStatus::FAILED);
    }

    /**
     * @param array $snapshot
     * @phpstan-param array<string, mixed> $snapshot
     * @return array
     * @phpstan-return array<string, mixed>
     * @throws JsonException
     */
    private function normalize(array $snapshot): array
    {
        return $this->rowReader->decode(json_encode($snapshot, JSON_THROW_ON_ERROR));
    }
}
