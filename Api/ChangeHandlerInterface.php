<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Api;

use Magebit\Mcp\Api\Data\ChangeActor;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Validation\ValidationException;

/**
 * One kind of change of the preview and apply flow. A module registers its implementation in the `handlers`
 * argument of {@see \Magebit\Mcp\Model\Change\ChangeHandlerPool}, keyed by the entity type its preview tool passes to
 * {@see ChangePlannerInterface::plan()}.
 *
 * The payload is the validated change that the preview tool built; it holds everything the outcome depends on.
 */
interface ChangeHandlerInterface
{
    /**
     * Magento resources of the Admin action this change mirrors; checked again under the user's current role at
     * apply and revert.
     *
     * @return string[]
     * @phpstan-return list<string>
     */
    public function getAclResources(): array;

    /**
     * Names of the locks `change.apply` takes before the transaction, in the order to take them: the order the
     * Admin flow of the same records takes them, so the two cannot deadlock. Read from the database, so call it
     * outside the transaction.
     *
     * @param int $entityId
     * @param array $payload
     * @phpstan-param array<string, mixed> $payload
     * @return string[]
     * @phpstan-return list<string>
     */
    public function getLockNames(int $entityId, array $payload): array;

    /**
     * A fresh read of every field the change writes and of every input its outcome depends on. The main rows are
     * read with locking reads (`SELECT ... FOR UPDATE`) in a fixed order, so inside the apply transaction they stay
     * held until commit. A row that does not exist cannot be locked: a handler whose outcome depends on a row being
     * absent must check that again in {@see apply()}. The same state gives the same array.
     *
     * @param int $entityId
     * @param array $payload
     * @phpstan-param array<string, mixed> $payload
     * @return array
     * @phpstan-return array<string, mixed>
     */
    public function snapshot(int $entityId, array $payload): array;

    /**
     * The changes, computed from that snapshot alone.
     *
     * @param array $snapshot
     * @phpstan-param array<string, mixed> $snapshot
     * @param array $payload
     * @phpstan-param array<string, mixed> $payload
     * @return array
     * @phpstan-return list<array{record: string, field: string, old: mixed, new: mixed}>
     * @throws ValidationException When the snapshot no longer supports the payload.
     */
    public function diff(array $snapshot, array $payload): array;

    /**
     * Why the change could not be reverted, or null. A change is reversible only when {@see restore()} gives every
     * record exactly its before value.
     *
     * @param array $snapshot State before the change.
     * @phpstan-param array<string, mixed> $snapshot
     * @param array $payload
     * @phpstan-param array<string, mixed> $payload
     * @return string|null
     */
    public function getRevertRefusal(array $snapshot, array $payload): ?string;

    /**
     * Carries out the change inside the apply transaction.
     *
     * @param int $entityId
     * @param array $payload
     * @phpstan-param array<string, mixed> $payload
     * @param ChangeActor $actor
     * @return void
     * @throws LocalizedException
     */
    public function apply(int $entityId, array $payload, ChangeActor $actor): void;

    /**
     * Restores the before state inside the apply transaction of a revert.
     *
     * @param int $entityId
     * @param array $before The original change's before snapshot.
     * @phpstan-param array<string, mixed> $before
     * @param array $payload The original change's payload.
     * @phpstan-param array<string, mixed> $payload
     * @param ChangeActor $actor
     * @return void
     * @throws LocalizedException
     */
    public function restore(int $entityId, array $before, array $payload, ChangeActor $actor): void;
}
