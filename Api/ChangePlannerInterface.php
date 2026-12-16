<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Api;

use Magento\Framework\Validation\ValidationException;

/**
 * Called by the preview tool of a kind of change, after it validated its input.
 */
interface ChangePlannerInterface
{
    /**
     * Saves a pending change for the Admin user and the connection of this call, valid for 15 minutes.
     *
     * @param ToolInterface $previewTool
     * @param string $entityType Key of the registered {@see ChangeHandlerInterface}.
     * @param int $entityId
     * @param array $payload
     * @phpstan-param array<string, mixed> $payload
     * @return array
     * @phpstan-return array{change_id: int, expires_at: string, reversible: bool, revert_refusal: string|null,
     *     changes: list<array{record: string, field: string, old: mixed, new: mixed}>}
     * @throws ValidationException When the handler's diff refuses the current state; nothing is saved.
     */
    public function plan(ToolInterface $previewTool, string $entityType, int $entityId, array $payload): array;
}
