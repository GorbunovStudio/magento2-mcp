<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Api;

/**
 * Optional for a change handler: replaces the values a preview could not know, such as the ID of a record the change
 * creates, once the change is applied.
 */
interface AppliedChangeResolverInterface
{
    /**
     * @param array $changes The changes the preview showed.
     * @phpstan-param list<array<string, mixed>> $changes
     * @param array $after The handler's snapshot taken right after the apply.
     * @phpstan-param array<string, mixed> $after
     * @return array The changes to store and return.
     * @phpstan-return list<array<string, mixed>>
     */
    public function resolveChanges(array $changes, array $after): array;
}
