<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Api\Data;

/**
 * Who applies a change, for a handler to name in its own history entries: the Admin username, the client name
 * (null for a connection created in the Admin) and the ID of the change a revert reverts.
 */
class ChangeActor
{
    /**
     * @param string $username
     * @param string|null $clientName
     * @param int|null $revertsChangeId
     */
    public function __construct(
        public readonly string $username,
        public readonly ?string $clientName = null,
        public readonly ?int $revertsChangeId = null
    ) {
    }
}
