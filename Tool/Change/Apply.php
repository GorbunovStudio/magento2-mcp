<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Tool\Change;

use Magebit\Mcp\Api\AppliedChangeResolverInterface;
use Magebit\Mcp\Api\ChangeHandlerInterface;
use Magebit\Mcp\Api\ContextualAclAwareInterface;
use Magebit\Mcp\Api\Data\ChangeActor;
use Magebit\Mcp\Api\ToolInterface;
use Magebit\Mcp\Api\ToolResultInterface;
use Magebit\Mcp\Exception\ChangeRefusedException;
use Magebit\Mcp\Exception\ForbiddenException;
use Magebit\Mcp\Model\Auth\AuthenticatedContext;
use Magebit\Mcp\Model\Auth\AuthenticatedContextProvider;
use Magebit\Mcp\Model\Change\ChangeHandlerPool;
use Magebit\Mcp\Model\Change\ChangeRowReader;
use Magebit\Mcp\Model\ResourceModel\Change as ChangeResource;
use Magebit\Mcp\Model\Tool\DisabledTools;
use Magebit\Mcp\Model\Tool\Schema\Builder\IntegerBuilder;
use Magebit\Mcp\Model\Tool\Schema\Schema;
use Magebit\Mcp\Model\Tool\ToolResult;
use Magebit\Mcp\Model\Tool\WriteMode;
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
 * MCP tool `change_apply`: applies a pending change from a preview, or a revert from `change_revert_preview`,
 * once, for the Admin user and the connection that previewed it.
 */
class Apply implements ToolInterface, ContextualAclAwareInterface
{
    public const TOOL_NAME = 'change.apply';
    public const ACL_RESOURCE = 'Magebit_Mcp::tool_change_apply';
    private const LOCK_TIMEOUT = 30;
    private const PREVIEW_AGAIN = 'Preview the change again.';

    /**
     * @param AuthenticatedContextProvider $contextProvider
     * @param ChangeHandlerPool $handlerPool
     * @param ChangeResource $resource
     * @param ChangeRowReader $rowReader
     * @param LockManagerInterface $lockManager
     * @param DateTime $dateTime
     * @param DisabledTools $disabledTools
     */
    public function __construct(
        private readonly AuthenticatedContextProvider $contextProvider,
        private readonly ChangeHandlerPool $handlerPool,
        private readonly ChangeResource $resource,
        private readonly ChangeRowReader $rowReader,
        private readonly LockManagerInterface $lockManager,
        private readonly DateTime $dateTime,
        private readonly DisabledTools $disabledTools
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getName(): string
    {
        return self::TOOL_NAME;
    }

    /**
     * @inheritDoc
     */
    public function getTitle(): string
    {
        return 'Apply Change';
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return 'Apply a pending change by its change ID, exactly as its preview showed it, or apply a revert '
            . 'prepared by change_revert_preview. Only the user and connection that previewed it can apply it, '
            . 'before the `expires_at` the preview returned, once. It is refused when a record changed since '
            . 'the preview. Returns the change ID, the changes made and whether the change can be reverted.';
    }

    /**
     * @inheritDoc
     */
    public function getInputSchema(): array
    {
        return Schema::object()
            ->integer('change_id', fn (IntegerBuilder $i) => $i
                ->minimum(1)
                ->description('The change ID returned by a preview tool or by change_revert_preview.')
                ->required())
            ->toArray();
    }

    /**
     * @inheritDoc
     */
    public function getAclResource(): string
    {
        return self::ACL_RESOURCE;
    }

    /**
     * @inheritDoc
     */
    public function getWriteMode(): WriteMode
    {
        return WriteMode::WRITE;
    }

    /**
     * @inheritDoc
     */
    public function getConfirmationRequired(): bool
    {
        return true;
    }

    /**
     * @inheritDoc
     */
    public function getContextualAclResources(array $arguments): array
    {
        return $this->rowReader->aclResources($arguments);
    }

    /**
     * @inheritDoc
     * @throws LocalizedException
     */
    public function execute(array $arguments): ToolResultInterface
    {
        $context = $this->contextProvider->get();
        $changeId = $arguments['change_id'] ?? null;
        $row = is_int($changeId) ? $this->resource->fetch($changeId) : null;
        if (!is_int($changeId) || $row === null) {
            throw new ChangeRefusedException(__('Unknown change ID.'));
        }
        $this->refuseEarly($context, $row);
        $handler = $this->handlerPool->get($this->rowReader->string($row, 'entity_type'));
        $entityId = $this->rowReader->int($row, 'entity_id');
        $payload = $this->rowReader->decode($row['payload_json'] ?? null);

        $locks = $handler->getLockNames($entityId, $payload);
        $acquired = [];
        try {
            foreach ($locks as $lockName) {
                if (!$this->lockManager->lock($lockName, self::LOCK_TIMEOUT)) {
                    throw new ChangeRefusedException(__('The records are busy. Try again in a moment.'));
                }
                $acquired[] = $lockName;
            }

            return $this->applyInTransaction($changeId, $handler, $entityId, $payload);
        } finally {
            foreach (array_reverse($acquired) as $lockName) {
                $this->lockManager->unlock($lockName);
            }
        }
    }

    /**
     * @param int $changeId
     * @param ChangeHandlerInterface $handler
     * @param int $entityId
     * @param array $payload
     * @phpstan-param array<string, mixed> $payload
     * @return ToolResultInterface
     * @throws LocalizedException
     */
    private function applyInTransaction(
        int $changeId,
        ChangeHandlerInterface $handler,
        int $entityId,
        array $payload
    ): ToolResultInterface {
        $connection = $this->resource->connection();
        $connection->beginTransaction();
        try {
            $row = $this->resource->fetch($changeId, true);
            $this->assertPending($row);
            $row = $row ?? [];
            $original = $this->lockOriginal($row);
            $before = $this->rowReader->decode($row['before_json']);
            if ($this->normalize($handler->snapshot($entityId, $payload)) !== $this->normalize($before)) {
                throw new ChangeRefusedException(__('The records changed since the preview. %1', self::PREVIEW_AGAIN));
            }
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
            $afterSnapshot = $handler->snapshot($entityId, $payload);
            /** @var list<array<string, mixed>> $changes */
            $changes = array_values($this->rowReader->decode($row['diff_json']));
            if ($handler instanceof AppliedChangeResolverInterface) {
                $changes = $handler->resolveChanges($changes, $afterSnapshot);
            }
            $this->resource->markApplied(
                $changeId,
                json_encode($afterSnapshot, JSON_THROW_ON_ERROR),
                $this->dateTime->gmtDate('Y-m-d H:i:s'),
                json_encode($changes, JSON_THROW_ON_ERROR)
            );
            $connection->commit();
        } catch (Throwable $e) {
            $connection->rollBack();
            throw $this->mapFailure($e);
        }

        $refusal = $this->rowReader->stringOrNull($row, 'revert_refusal');

        return ToolResult::text(
            json_encode([
                'change_id' => $changeId,
                'reversible' => $refusal === null,
                'revert_refusal' => $refusal,
                'changes' => $changes,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ['change_id' => $changeId, 'entity_type' => $this->rowReader->string($row, 'entity_type'), 'entity_id' => $entityId]
        );
    }

    /**
     * Refusals that need no lock: the user, the connection, the tool selection and the state of the row.
     *
     * @param AuthenticatedContext $context
     * @param array $row
     * @phpstan-param array<string, mixed> $row
     * @return void
     * @throws ForbiddenException
     * @throws LocalizedException
     */
    private function refuseEarly(AuthenticatedContext $context, array $row): void
    {
        if ($this->rowReader->intOrNull($row, 'admin_user_id') !== $context->getAdminUserId()) {
            throw new ForbiddenException('This change was previewed by another Admin user.');
        }
        $clientId = $this->rowReader->intOrNull($row, 'oauth_client_id');
        $sameConnection = $clientId !== null
            ? $clientId === $context->token->getOAuthClientId()
            : $this->rowReader->intOrNull($row, 'token_id') === $context->token->getId();
        if (!$sameConnection) {
            throw new ForbiddenException('This change was previewed through another connection.');
        }
        $tools = [$this->rowReader->string($row, 'tool')];
        $originalId = $this->rowReader->intOrNull($row, 'reverts_change_id');
        $original = $originalId === null ? null : $this->resource->fetch($originalId);
        if ($original !== null) {
            $tools[] = $this->rowReader->string($original, 'tool');
        }
        $scopes = $context->token->getScopes();
        foreach ($tools as $tool) {
            if ($this->disabledTools->isDisabled($tool) || ($scopes !== null && !in_array($tool, $scopes, true))) {
                throw new ForbiddenException('This connection does not offer the tool that previewed the change.');
            }
        }
        $this->assertPending($row);
    }

    /**
     * @param array|null $row
     * @phpstan-param array<string, mixed>|null $row
     * @return void
     * @throws LocalizedException
     */
    private function assertPending(?array $row): void
    {
        if ($row === null) {
            throw new ChangeRefusedException(__('Unknown change ID.'));
        }
        if ($this->rowReader->stringOrNull($row, 'applied_at') !== null) {
            throw new ChangeRefusedException(__('This change was already applied.'));
        }
        $this->assertNotExpired($row);
    }

    /**
     * @param array $row
     * @phpstan-param array<string, mixed> $row
     * @return void
     * @throws LocalizedException
     */
    private function assertNotExpired(array $row): void
    {
        if ($this->rowReader->string($row, 'expires_at') <= $this->dateTime->gmtDate('Y-m-d H:i:s')) {
            throw new ChangeRefusedException(__('This change expired. %1', self::PREVIEW_AGAIN));
        }
    }

    /**
     * For a revert row, locks the original row and refuses when another applied revert links to it.
     *
     * @param array $row
     * @phpstan-param array<string, mixed> $row
     * @return array|null The original row.
     * @phpstan-return array<string, mixed>|null
     * @throws LocalizedException
     */
    private function lockOriginal(array $row): ?array
    {
        $originalId = $this->rowReader->intOrNull($row, 'reverts_change_id');
        if ($originalId === null) {
            return null;
        }
        $original = $this->resource->fetch($originalId, true);
        if ($original === null) {
            throw new ChangeRefusedException(__('The change to revert no longer exists.'));
        }
        $revertId = $this->resource->findAppliedRevertId($originalId, $this->rowReader->int($row, 'change_id'));
        if ($revertId !== null) {
            throw new ChangeRefusedException(__('Change #%1 was already reverted by change #%2.', $originalId, $revertId));
        }

        return $original;
    }

    /**
     * Maps a failure as the Admin Edit Email action does: Magento's validation reasons reach the client, anything
     * else becomes a generic failure that the handler logs.
     *
     * @param Throwable $e
     * @return Throwable
     */
    private function mapFailure(Throwable $e): Throwable
    {
        if (($e instanceof InputException || $e instanceof ValidationException) && !$e->getPrevious()) {
            $messages = [];
            foreach ($e->getErrors() as $error) {
                $messages[] = $error->getMessage();
            }

            return new ChangeRefusedException(new Phrase($messages ? implode(' ', $messages) : $e->getMessage()));
        }
        if (($e instanceof InputMismatchException || $e instanceof AlreadyExistsException) && !$e->getPrevious()) {
            return new ChangeRefusedException(new Phrase($e->getMessage()));
        }
        if ($e instanceof ForbiddenException || $e instanceof ChangeRefusedException) {
            return $e;
        }

        return new RuntimeException('Applying the change failed.', 0, $e);
    }

    /**
     * @param array $snapshot
     * @phpstan-param array<int|string, mixed> $snapshot
     * @return mixed
     */
    private function normalize(array $snapshot): mixed
    {
        return json_decode(json_encode($snapshot, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }
}
