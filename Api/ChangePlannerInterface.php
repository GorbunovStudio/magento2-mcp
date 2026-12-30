<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Api;

use Magebit\Mcp\Api\Data\PlannedChange;
use Magebit\Mcp\Api\Data\PreparedChange;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Validation\ValidationException;

/**
 * Saves the pending change of a change tool.
 */
interface ChangePlannerInterface
{
    /**
     * Saves a pending change for the Admin user, the connection and the approval method of this call.
     *
     * @param ChangeToolInterface $tool
     * @param PreparedChange $change
     * @param array $arguments The call's arguments, which an approval in the chat must repeat.
     * @phpstan-param array<string, mixed> $arguments
     * @return PlannedChange
     * @throws ValidationException When the handler refuses the current state; nothing is saved.
     * @throws LocalizedException
     */
    public function plan(ChangeToolInterface $tool, PreparedChange $change, array $arguments): PlannedChange;
}
