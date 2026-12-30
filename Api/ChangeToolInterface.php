<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Api;

use Magebit\Mcp\Api\Data\PreparedChange;
use Magento\Framework\Exception\LocalizedException;

/**
 * A tool that requests one kind of change, named after the action it performs. Extend
 * {@see \Magebit\Mcp\Tool\Change\AbstractChangeTool}, which saves the change, asks for the approval and applies it.
 */
interface ChangeToolInterface extends ToolInterface
{
    /**
     * Validates the requested change and builds its payload. Changes nothing.
     *
     * @param array $arguments The call's arguments without `approved_change_id`.
     * @phpstan-param array<string, mixed> $arguments
     * @return PreparedChange
     * @throws LocalizedException
     */
    public function prepare(array $arguments): PreparedChange;
}
