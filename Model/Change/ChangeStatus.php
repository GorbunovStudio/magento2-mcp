<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Change;

/**
 * Outcome of a decision about a pending change, as `change.decide` reports it to the page.
 */
enum ChangeStatus: string
{
    case WAITING = 'waiting';
    case APPLIED = 'applied';
    case CANCELLED = 'cancelled';
    case EXPIRED = 'expired';
    case OUTDATED = 'outdated';
    case REFUSED = 'refused';
    case UNKNOWN = 'unknown';
    case FAILED = 'failed';
}
