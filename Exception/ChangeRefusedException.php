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
 * `change.apply` or `change.revert_preview` refuses a change for a reason its message states, such as an expired
 * preview or records that changed since. The message reaches the client verbatim.
 */
class ChangeRefusedException extends LocalizedException
{
}
