<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Exception;

use Magebit\Mcp\Model\Change\ChangeStatus;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;

/**
 * A change is refused for a reason its message states, such as an expired preview or records that changed since. The
 * message reaches the client verbatim; the status tells the approval page what the refusal means for its buttons.
 */
class ChangeRefusedException extends LocalizedException
{
    /**
     * @param Phrase $phrase
     * @param ChangeStatus $status
     */
    public function __construct(Phrase $phrase, public readonly ChangeStatus $status = ChangeStatus::REFUSED)
    {
        parent::__construct($phrase);
    }
}
