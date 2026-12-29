<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Exception;

use Magento\Framework\Exception\LocalizedException;

/**
 * Thrown when another request holds the lock on the turned-off tools list for longer than a change should take.
 */
class ToolListBusyException extends LocalizedException
{
}
