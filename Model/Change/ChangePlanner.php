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
use Magebit\Mcp\Api\ToolInterface;
use Magebit\Mcp\Model\Config\ModuleConfig;
use Magebit\Mcp\Model\ResourceModel\Change as ChangeResource;
use Magento\Framework\Stdlib\DateTime\DateTime;

/**
 * Saves the pending change of a preview tool: one snapshot of the handler feeds the diff and the revert refusal.
 */
class ChangePlanner implements ChangePlannerInterface
{
    /**
     * @param ChangeHandlerPool $handlerPool
     * @param ChangeResource $resource
     * @param ConnectionColumns $connectionColumns
     * @param DateTime $dateTime
     * @param ModuleConfig $moduleConfig
     */
    public function __construct(
        private readonly ChangeHandlerPool $handlerPool,
        private readonly ChangeResource $resource,
        private readonly ConnectionColumns $connectionColumns,
        private readonly DateTime $dateTime,
        private readonly ModuleConfig $moduleConfig
    ) {
    }

    /**
     * @inheritDoc
     * @throws JsonException
     */
    public function plan(ToolInterface $previewTool, string $entityType, int $entityId, array $payload): array
    {
        $handler = $this->handlerPool->get($entityType);
        $snapshot = $handler->snapshot($entityId, $payload);
        $changes = $handler->diff($snapshot, $payload);
        $revertRefusal = $handler->getRevertRefusal($snapshot, $payload);
        $connection = $this->connectionColumns->get();

        $now = $this->dateTime->gmtTimestamp();
        $expiresAt = $this->dateTime->gmtDate('Y-m-d H:i:s', $now + $this->moduleConfig->getChangeLifetimeSeconds());
        $this->resource->deleteExpiredPending($this->dateTime->gmtDate('Y-m-d H:i:s', $now));
        $changeId = $this->resource->insertRow($connection + [
            'tool' => $previewTool->getName(),
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'payload_json' => json_encode($payload, JSON_THROW_ON_ERROR),
            'diff_json' => json_encode($changes, JSON_THROW_ON_ERROR),
            'before_json' => json_encode($snapshot, JSON_THROW_ON_ERROR),
            'acl_resources_json' => json_encode(
                array_values(array_unique([$previewTool->getAclResource(), ...$handler->getAclResources()])),
                JSON_THROW_ON_ERROR
            ),
            'revert_refusal' => $revertRefusal,
            'expires_at' => $expiresAt,
        ]);

        return [
            'change_id' => $changeId,
            'expires_at' => $expiresAt,
            'reversible' => $revertRefusal === null,
            'revert_refusal' => $revertRefusal,
            'changes' => $changes,
        ];
    }
}
