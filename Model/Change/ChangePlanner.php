<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Change;

use JsonException;
use Magebit\Mcp\Api\ChangePlannerInterface;
use Magebit\Mcp\Api\ChangeToolInterface;
use Magebit\Mcp\Api\Data\PlannedChange;
use Magebit\Mcp\Api\Data\PreparedChange;
use Magebit\Mcp\Exception\ChangeRefusedException;
use Magebit\Mcp\Model\Auth\ApprovalMethod;
use Magebit\Mcp\Model\Config\ModuleConfig;
use Magebit\Mcp\Model\ResourceModel\Change as ChangeResource;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Random\RandomException;

/**
 * Saves the pending change of a change tool: one snapshot of the handler feeds the diff, the revert refusal and the
 * preview.
 */
class ChangePlanner implements ChangePlannerInterface
{
    public const REVERT_OF_REVERT = 'An undo cannot be undone; ask for the change again instead.';

    /**
     * @param ChangeHandlerPool $handlerPool
     * @param ChangeResource $resource
     * @param ChangeRowReader $rowReader
     * @param ConnectionColumns $connectionColumns
     * @param DateTime $dateTime
     * @param ModuleConfig $moduleConfig
     */
    public function __construct(
        private readonly ChangeHandlerPool $handlerPool,
        private readonly ChangeResource $resource,
        private readonly ChangeRowReader $rowReader,
        private readonly ConnectionColumns $connectionColumns,
        private readonly DateTime $dateTime,
        private readonly ModuleConfig $moduleConfig
    ) {
    }

    /**
     * @inheritDoc
     * @throws JsonException
     * @throws RandomException
     */
    public function plan(ChangeToolInterface $tool, PreparedChange $change, array $arguments): PlannedChange
    {
        $handler = $this->handlerPool->get($change->entityType);
        $snapshot = $handler->snapshot($change->entityId, $change->payload);
        if ($change->revertsChangeId === null) {
            $changes = $handler->diff($snapshot, $change->payload);
            $revertRefusal = $handler->getRevertRefusal($snapshot, $change->payload);
            $preview = $handler->getPreview($snapshot, $change->payload);
            $resources = [$tool->getAclResource(), ...$handler->getAclResources()];
        } else {
            $original = $this->resource->fetch($change->revertsChangeId) ?? [];
            $current = $this->rowReader->decode(json_encode($snapshot, JSON_THROW_ON_ERROR));
            if ($current !== $this->rowReader->decode($original['after_json'] ?? null)) {
                throw new ChangeRefusedException(
                    __('The records changed since the change was applied, so it cannot be undone.'),
                    ChangeStatus::OUTDATED
                );
            }
            $changes = $this->swapped($this->rowReader->decode($original['diff_json'] ?? null));
            $revertRefusal = self::REVERT_OF_REVERT;
            $before = $this->rowReader->decode($original['before_json'] ?? null);
            $preview = $handler->getRevertPreview($before, $current, $change->payload);
            $resources = [...$this->rowReader->rowAclResources($original), $tool->getAclResource()];
        }

        $connection = $this->connectionColumns->get();
        $approvalCode = $connection['approval_method'] === ApprovalMethod::CHAT->value
            ? null
            : rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = $this->dateTime->gmtTimestamp();
        $expires = $now + $this->moduleConfig->getChangeLifetimeSeconds();
        $this->resource->deleteExpiredPending($this->dateTime->gmtDate('Y-m-d H:i:s', $now));
        $changeId = $this->resource->insertRow($connection + [
            'tool' => $tool->getName(),
            'entity_type' => $change->entityType,
            'entity_id' => $change->entityId,
            'arguments_json' => json_encode($arguments, JSON_THROW_ON_ERROR),
            'payload_json' => json_encode($change->payload, JSON_THROW_ON_ERROR),
            'diff_json' => json_encode($changes, JSON_THROW_ON_ERROR),
            'before_json' => json_encode($snapshot, JSON_THROW_ON_ERROR),
            'acl_resources_json' => json_encode(array_values(array_unique($resources)), JSON_THROW_ON_ERROR),
            'approval_code_hash' => $approvalCode === null ? null : ChangeResource::hashApprovalCode($approvalCode),
            'revert_refusal' => $revertRefusal,
            'reverts_change_id' => $change->revertsChangeId,
            'expires_at' => $this->dateTime->gmtDate('Y-m-d H:i:s', $expires),
        ]);

        return new PlannedChange(
            $changeId,
            $this->dateTime->gmtDate('Y-m-d\TH:i:s\Z', $expires),
            $revertRefusal === null,
            $preview,
            $approvalCode
        );
    }

    /**
     * @param array $changes
     * @phpstan-param array<array-key, mixed> $changes
     * @return array
     * @phpstan-return list<array<string, mixed>>
     */
    private function swapped(array $changes): array
    {
        $swapped = [];
        foreach ($changes as $line) {
            if (is_array($line)) {
                /** @var array<string, mixed> $line */
                $swapped[] = ['old' => $line['new'] ?? null, 'new' => $line['old'] ?? null] + $line;
            }
        }

        return $swapped;
    }
}
