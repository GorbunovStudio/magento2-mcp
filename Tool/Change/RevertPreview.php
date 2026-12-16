<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Tool\Change;

use JsonException;
use Magebit\Mcp\Api\ContextualAclAwareInterface;
use Magebit\Mcp\Api\ToolInterface;
use Magebit\Mcp\Api\ToolResultInterface;
use Magebit\Mcp\Exception\ChangeRefusedException;
use Magebit\Mcp\Exception\ForbiddenException;
use Magebit\Mcp\Model\Auth\AuthenticatedContextProvider;
use Magebit\Mcp\Model\Change\ChangeHandlerPool;
use Magebit\Mcp\Model\Change\ChangeRowReader;
use Magebit\Mcp\Model\Change\ConnectionColumns;
use Magebit\Mcp\Model\Config\ModuleConfig;
use Magebit\Mcp\Model\ResourceModel\Change as ChangeResource;
use Magebit\Mcp\Model\Tool\DisabledTools;
use Magebit\Mcp\Model\Tool\Schema\Builder\IntegerBuilder;
use Magebit\Mcp\Model\Tool\Schema\Schema;
use Magebit\Mcp\Model\Tool\ToolResult;
use Magebit\Mcp\Model\Tool\WriteMode;
use Magento\Framework\Stdlib\DateTime\DateTime;

/**
 * MCP tool `change_revert_preview`: prepares restoring the before state of an applied change. Applying the returned
 * change ID with `change_apply` carries it out.
 */
class RevertPreview implements ToolInterface, ContextualAclAwareInterface
{
    public const TOOL_NAME = 'change.revert_preview';
    public const ACL_RESOURCE = 'Magebit_Mcp::tool_change_revert_preview';

    /**
     * @param AuthenticatedContextProvider $contextProvider
     * @param ChangeHandlerPool $handlerPool
     * @param ChangeResource $resource
     * @param ChangeRowReader $rowReader
     * @param ConnectionColumns $connectionColumns
     * @param DateTime $dateTime
     * @param ModuleConfig $moduleConfig
     * @param DisabledTools $disabledTools
     */
    public function __construct(
        private readonly AuthenticatedContextProvider $contextProvider,
        private readonly ChangeHandlerPool $handlerPool,
        private readonly ChangeResource $resource,
        private readonly ChangeRowReader $rowReader,
        private readonly ConnectionColumns $connectionColumns,
        private readonly DateTime $dateTime,
        private readonly ModuleConfig $moduleConfig,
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
        return 'Preview Revert of a Change';
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return 'Prepare restoring the before values of an applied change, by its change ID. Returns what the '
            . 'revert would change and a new change ID that change_apply applies before the returned `expires_at`. It is '
            . 'refused for a change that cannot be reverted, one that was already reverted, a revert, and a '
            . 'change whose records changed since it was applied.';
    }

    /**
     * @inheritDoc
     */
    public function getInputSchema(): array
    {
        return Schema::object()
            ->integer('change_id', fn (IntegerBuilder $i) => $i
                ->minimum(1)
                ->description('The ID of the applied change to revert, as change_apply returned it.')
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
        return WriteMode::READ;
    }

    /**
     * @inheritDoc
     */
    public function getConfirmationRequired(): bool
    {
        return false;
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
     * @throws JsonException
     */
    public function execute(array $arguments): ToolResultInterface
    {
        $changeId = $arguments['change_id'] ?? null;
        $original = is_int($changeId) ? $this->resource->fetch($changeId) : null;
        if (!is_int($changeId) || $original === null || $this->rowReader->stringOrNull($original, 'applied_at') === null) {
            throw new ChangeRefusedException(__('Unknown or not applied change ID.'));
        }
        $this->assertToolOffered($this->rowReader->string($original, 'tool'));
        if ($this->rowReader->intOrNull($original, 'reverts_change_id') !== null) {
            throw new ChangeRefusedException(__('A revert cannot be reverted; preview the change again instead.'));
        }
        $revertId = $this->resource->findAppliedRevertId($changeId);
        if ($revertId !== null) {
            throw new ChangeRefusedException(__('Change #%1 was already reverted by change #%2.', $changeId, $revertId));
        }
        $revertRefusal = $this->rowReader->stringOrNull($original, 'revert_refusal');
        if ($revertRefusal !== null) {
            throw new ChangeRefusedException(__('%1', $revertRefusal));
        }

        $entityType = $this->rowReader->string($original, 'entity_type');
        $entityId = $this->rowReader->int($original, 'entity_id');
        $handler = $this->handlerPool->get($entityType);
        $payload = $this->rowReader->decode($original['payload_json'] ?? null);
        $snapshot = $handler->snapshot($entityId, $payload);
        $current = json_encode($snapshot, JSON_THROW_ON_ERROR);
        $after = $this->rowReader->decode($original['after_json'] ?? null);
        if (json_decode($current, true) !== $after) {
            throw new ChangeRefusedException(__('The records changed since the change was applied.'));
        }

        $changes = [];
        foreach ($this->rowReader->decode($original['diff_json'] ?? null) as $line) {
            if (is_array($line)) {
                $changes[] = ['old' => $line['new'] ?? null, 'new' => $line['old'] ?? null] + $line;
            }
        }
        $now = $this->dateTime->gmtTimestamp();
        $lifetime = $this->moduleConfig->getChangeLifetimeSeconds();
        $expiresAt = $this->dateTime->gmtDate('Y-m-d H:i:s', $now + $lifetime);
        $refusal = 'A revert cannot be reverted; preview the change again.';
        $revertChangeId = $this->resource->insertRow($this->connectionColumns->get() + [
            'tool' => self::TOOL_NAME,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'payload_json' => $this->rowReader->string($original, 'payload_json'),
            'diff_json' => json_encode($changes, JSON_THROW_ON_ERROR),
            'before_json' => $current,
            'acl_resources_json' => json_encode(
                array_values(array_unique([
                    ...$this->rowReader->aclResources($arguments),
                    self::ACL_RESOURCE,
                ])),
                JSON_THROW_ON_ERROR
            ),
            'revert_refusal' => $refusal,
            'reverts_change_id' => $changeId,
            'expires_at' => $expiresAt,
        ]);

        return ToolResult::text(
            json_encode([
                'change_id' => $revertChangeId,
                'reverts_change_id' => $changeId,
                'expires_at' => $expiresAt,
                'reversible' => false,
                'revert_refusal' => $refusal,
                'changes' => $changes,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ['change_id' => $revertChangeId, 'reverts_change_id' => $changeId]
        );
    }

    /**
     * @param string $tool The tool that made the original change.
     * @return void
     * @throws ForbiddenException
     */
    private function assertToolOffered(string $tool): void
    {
        $scopes = $this->contextProvider->get()->token->getScopes();
        if ($this->disabledTools->isDisabled($tool) || ($scopes !== null && !in_array($tool, $scopes, true))) {
            throw new ForbiddenException('This connection does not offer the tool that made the change.');
        }
    }
}
