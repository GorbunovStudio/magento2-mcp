<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Tool;

use JsonException;
use Magebit\Mcp\Api\StructuredToolResultInterface;

/**
 * Immutable default implementation of {@see StructuredToolResultInterface}.
 */
class StructuredToolResult implements StructuredToolResultInterface
{
    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $auditSummary
     * @param array<int, array<string, mixed>> $content
     */
    public function __construct(
        private readonly array $data,
        private readonly array $meta = [],
        private readonly array $auditSummary = [],
        private readonly array $content = []
    ) {
    }

    /**
     * The same data in one JSON text block as well, for clients that read only text.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $auditSummary
     * @return self
     * @throws JsonException
     */
    // phpcs:ignore Magento2.Functions.StaticFunction
    public static function withTextCopy(array $data, array $auditSummary = []): self
    {
        return new self($data, [], $auditSummary, [[
            'type' => 'text',
            'text' => json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]]);
    }

    /**
     * @inheritDoc
     */
    public function getContent(): array
    {
        return $this->content;
    }

    /**
     * @inheritDoc
     */
    public function isError(): bool
    {
        return false;
    }

    /**
     * @inheritDoc
     */
    public function getAuditSummary(): array
    {
        return $this->auditSummary;
    }

    /**
     * @inheritDoc
     */
    public function getStructuredContent(): array
    {
        return $this->data;
    }

    /**
     * @inheritDoc
     */
    public function getMeta(): array
    {
        return $this->meta;
    }
}
