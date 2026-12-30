<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Change;

use JsonException;
use Magebit\Mcp\Model\ResourceModel\Change as ChangeResource;
use RuntimeException;

/**
 * Reads change rows and their JSON columns for the change tools.
 */
class ChangeRowReader
{
    /**
     * @param ChangeResource $resource
     */
    public function __construct(private readonly ChangeResource $resource)
    {
    }

    /**
     * @param array $arguments
     * @phpstan-param array<string, mixed> $arguments
     * @return string[] The `acl_resources_json` of the row the arguments name; empty when it cannot be read.
     * @phpstan-return list<string>
     */
    public function aclResources(array $arguments): array
    {
        $changeId = $arguments['change_id'] ?? null;
        if (!is_int($changeId) || $changeId < 1) {
            return [];
        }
        $row = $this->resource->fetch($changeId);

        return $row === null ? [] : $this->rowAclResources($row);
    }

    /**
     * @param array $row
     * @phpstan-param array<string, mixed> $row
     * @return string[]
     * @phpstan-return list<string>
     */
    public function rowAclResources(array $row): array
    {
        return array_values(array_filter($this->decode($row['acl_resources_json'] ?? null), 'is_string'));
    }

    /**
     * @param mixed $json
     * @return array
     * @phpstan-return array<string, mixed>
     */
    public function decode(mixed $json): array
    {
        if (!is_string($json)) {
            return [];
        }
        try {
            $value = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return is_array($value) ? $value : [];
    }

    /**
     * @param array $row
     * @phpstan-param array<string, mixed> $row
     * @param string $column
     * @return string
     * @throws RuntimeException
     */
    public function string(array $row, string $column): string
    {
        $value = $row[$column] ?? null;
        if (!is_string($value)) {
            throw new RuntimeException(sprintf('Change column %s is not a string.', $column));
        }

        return $value;
    }

    /**
     * @param array $row
     * @phpstan-param array<string, mixed> $row
     * @param string $column
     * @return string|null
     */
    public function stringOrNull(array $row, string $column): ?string
    {
        $value = $row[$column] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * @param array $row
     * @phpstan-param array<string, mixed> $row
     * @param string $column
     * @return int
     * @throws RuntimeException
     */
    public function int(array $row, string $column): int
    {
        $value = $row[$column] ?? null;
        if (!is_numeric($value)) {
            throw new RuntimeException(sprintf('Change column %s is not a number.', $column));
        }

        return (int) $value;
    }

    /**
     * @param array $row
     * @phpstan-param array<string, mixed> $row
     * @param string $column
     * @return int|null
     */
    public function intOrNull(array $row, string $column): ?int
    {
        $value = $row[$column] ?? null;

        return is_numeric($value) ? (int) $value : null;
    }
}
