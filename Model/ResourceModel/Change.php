<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\ResourceModel;

use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use RuntimeException;

/**
 * Storage of `magebit_mcp_change`: pending and applied changes as plain rows.
 */
class Change extends AbstractDb
{
    /**
     * @inheritDoc
     */
    protected function _construct(): void
    {
        $this->_init('magebit_mcp_change', 'change_id');
    }

    /**
     * @return Mysql
     * @throws RuntimeException
     */
    public function connection(): Mysql
    {
        $connection = $this->getConnection();
        if (!$connection instanceof Mysql) {
            throw new RuntimeException('No database connection.');
        }

        return $connection;
    }

    /**
     * @param int $changeId
     * @param bool $forUpdate Lock the row until the transaction ends; outside one, only wait for its writer.
     * @return array|null
     * @phpstan-return array<string, mixed>|null
     */
    public function fetch(int $changeId, bool $forUpdate = false): ?array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->getMainTable())
            ->where('change_id = ?', $changeId);
        if ($forUpdate) {
            $select->forUpdate(true);
        }
        $row = $connection->fetchRow($select);

        return is_array($row) ? $row : null;
    }

    /**
     * Waits for an approval that is still running, so its caller sees the committed outcome.
     *
     * @param string $approvalCode
     * @return array|null The change this code approves.
     * @phpstan-return array<string, mixed>|null
     */
    public function fetchByApprovalCode(string $approvalCode): ?array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->getMainTable())
            ->where('approval_code_hash = ?', self::hashApprovalCode($approvalCode))
            ->forUpdate(true);
        $row = $connection->fetchRow($select);

        return is_array($row) ? $row : null;
    }

    /**
     * @param string $approvalCode
     * @return string
     */
    // phpcs:ignore Magento2.Functions.StaticFunction
    public static function hashApprovalCode(string $approvalCode): string
    {
        return hash('sha256', $approvalCode);
    }

    /**
     * @param array $row
     * @phpstan-param array<string, mixed> $row
     * @return int The new change ID.
     */
    public function insertRow(array $row): int
    {
        $connection = $this->connection();
        $connection->insert($this->getMainTable(), $row);

        return (int) $connection->lastInsertId($this->getMainTable());
    }

    /**
     * @param int $changeId
     * @param string $afterJson
     * @param string $appliedAt
     * @param string $diffJson The changes as applied.
     * @return void
     */
    public function markApplied(int $changeId, string $afterJson, string $appliedAt, string $diffJson): void
    {
        $this->connection()->update(
            $this->getMainTable(),
            ['after_json' => $afterJson, 'applied_at' => $appliedAt, 'diff_json' => $diffJson],
            ['change_id = ?' => $changeId]
        );
    }

    /**
     * Cancels a pending change; an applied one stays as it is.
     *
     * @param int $changeId
     * @param string $cancelledAt UTC
     * @return void
     */
    public function cancel(int $changeId, string $cancelledAt): void
    {
        $this->connection()->update(
            $this->getMainTable(),
            ['cancelled_at' => $cancelledAt],
            ['change_id = ?' => $changeId, 'applied_at IS NULL', 'cancelled_at IS NULL']
        );
    }

    /**
     * Deletes the expired changes that were never applied, cancelled ones included.
     *
     * @param string $now UTC
     * @return void
     */
    public function deleteExpiredPending(string $now): void
    {
        $this->connection()->delete(
            $this->getMainTable(),
            ['applied_at IS NULL', 'expires_at < ?' => $now]
        );
    }

    /**
     * @param int $originalId
     * @param int $exceptChangeId A revert row that is not counted.
     * @return int|null ID of an applied revert of the change.
     */
    public function findAppliedRevertId(int $originalId, int $exceptChangeId = 0): ?int
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->getMainTable(), ['change_id'])
            ->where('reverts_change_id = ?', $originalId)
            ->where('applied_at IS NOT NULL')
            ->where('change_id <> ?', $exceptChangeId)
            ->limit(1);
        $id = $connection->fetchOne($select);

        return is_numeric($id) ? (int) $id : null;
    }
}
