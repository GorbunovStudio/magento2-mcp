<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Api\Data;

/**
 * A saved pending change. The approval code exists only here and in the page's content; the row keeps its hash.
 */
class PlannedChange
{
    /**
     * @param int $changeId
     * @param string $expiresAt UTC, ISO 8601.
     * @param bool $canUndo
     * @param ChangePreview $preview
     * @param string|null $approvalCode Null when the change is approved in the chat.
     */
    public function __construct(
        public readonly int $changeId,
        public readonly string $expiresAt,
        public readonly bool $canUndo,
        public readonly ChangePreview $preview,
        public readonly ?string $approvalCode
    ) {
    }
}
