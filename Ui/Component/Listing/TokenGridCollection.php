<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Ui\Component\Listing;

use Magebit\Mcp\Model\Adminhtml\ConnectionOwnerGuard;
use Magento\Framework\Data\Collection\Db\FetchStrategyInterface as FetchStrategy;
use Magento\Framework\Data\Collection\EntityFactoryInterface as EntityFactory;
use Magento\Framework\Event\ManagerInterface as EventManager;
use Magento\Framework\View\Element\UiComponent\DataProvider\SearchResult;
use Psr\Log\LoggerInterface as Logger;

/**
 * Data source of the connections grid: every `magebit_mcp_token` column except the token hash, which the grid
 * never shows and which should not travel to the browser in its JSON. A user whose role lacks the MCP Connections
 * permission gets only their own connections that are not revoked.
 */
class TokenGridCollection extends SearchResult
{
    private const HIDDEN_COLUMNS = ['token_hash'];

    /**
     * @param EntityFactory $entityFactory
     * @param Logger $logger
     * @param FetchStrategy $fetchStrategy
     * @param EventManager $eventManager
     * @param string $mainTable
     * @param string|null $resourceModel
     * @param string|null $identifierName
     * @param string|null $connectionName
     * @param ConnectionOwnerGuard|null $ownerGuard
     */
    public function __construct(
        EntityFactory $entityFactory,
        Logger $logger,
        FetchStrategy $fetchStrategy,
        EventManager $eventManager,
        $mainTable,
        $resourceModel = null,
        $identifierName = null,
        $connectionName = null,
        private ?ConnectionOwnerGuard $ownerGuard = null
    ) {
        parent::__construct(
            $entityFactory,
            $logger,
            $fetchStrategy,
            $eventManager,
            $mainTable,
            $resourceModel,
            $identifierName,
            $connectionName
        );
    }

    /**
     * @param array<int, string> $tableColumns
     * @return array<int, string>
     */
    public static function visibleColumns(array $tableColumns): array
    {
        return array_values(array_diff($tableColumns, self::HIDDEN_COLUMNS));
    }

    /**
     * @return $this
     */
    protected function _initSelect()
    {
        $columns = array_keys($this->getConnection()->describeTable($this->getMainTable()));
        $this->getSelect()->from(['main_table' => $this->getMainTable()], self::visibleColumns($columns));
        return $this;
    }

    /**
     * @return void
     */
    protected function _renderFiltersBefore()
    {
        $ownUserId = $this->ownerGuard?->ownOnlyUserId();
        if ($ownUserId !== null) {
            $this->getSelect()
                ->where('main_table.admin_user_id = ?', $ownUserId)
                ->where('main_table.revoked_at IS NULL');
        }
        parent::_renderFiltersBefore();
    }
}
