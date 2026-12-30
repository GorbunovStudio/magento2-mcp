<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Ui\Component\Listing;

use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\View\Element\UiComponent\DataProvider\SearchResult;

/**
 * Data source of the Changes grid: applied changes only, without the stored snapshots, and the ID of the applied
 * revert of each change. A pending revert does not count.
 */
class ChangeGridCollection extends SearchResult
{
    private const COLUMNS = [
        'change_id', 'admin_user_id', 'admin_username', 'client_name', 'tool', 'approval_method', 'entity_type',
        'entity_id', 'diff_json', 'revert_refusal', 'reverts_change_id', 'created_at', 'applied_at',
    ];

    /**
     * @return $this
     */
    protected function _initSelect()
    {
        $connection = $this->getConnection();
        $revert = $connection->select()
            ->from(['revert' => $this->getMainTable()], ['MIN(revert.change_id)'])
            ->where('revert.reverts_change_id = main_table.change_id')
            ->where('revert.applied_at IS NOT NULL');
        $this->getSelect()
            ->from(['main_table' => $this->getMainTable()], self::COLUMNS)
            ->columns(['reverted_by_change_id' => new Expression('(' . $revert->assemble() . ')')])
            ->where('main_table.applied_at IS NOT NULL');
        return $this;
    }
}
