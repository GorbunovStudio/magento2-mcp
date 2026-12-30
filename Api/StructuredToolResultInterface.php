<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Api;

/**
 * A tool result with data for the assistant (`structuredContent`) and content that only the tool's page reads
 * (`_meta`). Never put page-only content in the structured data or in the text.
 */
interface StructuredToolResultInterface extends ToolResultInterface
{
    /**
     * @return array<string, mixed>
     */
    public function getStructuredContent(): array;

    /**
     * @return array<string, mixed> Empty when the result has no page content.
     */
    public function getMeta(): array;
}
