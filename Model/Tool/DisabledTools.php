<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Tool;

use Magebit\Mcp\Exception\ToolListBusyException;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Lock\LockManagerInterface;

/**
 * Admin-managed set of disabled MCP tools. Disabled tools behave exactly like
 * unregistered ones on the wire.
 */
class DisabledTools
{
    public const XML_PATH_DISABLED_TOOLS = 'magebit_mcp/tools/disabled';

    private const LOCK_NAME = 'magebit_mcp_tools_disabled';

    /**
     * @var list<string>|null
     */
    private ?array $cache = null;

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param WriterInterface $configWriter
     * @param TypeListInterface $cacheTypeList
     * @param ResourceConnection $resourceConnection
     * @param LockManagerInterface $lockManager
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly WriterInterface $configWriter,
        private readonly TypeListInterface $cacheTypeList,
        private readonly ResourceConnection $resourceConnection,
        private readonly LockManagerInterface $lockManager
    ) {
    }

    /**
     * Memoized per instance so repeated calls within one request (a ~150-tool
     * loop, or back-to-back setDisabled() calls) don't re-parse or re-read
     * stale config.
     *
     * @return list<string>
     */
    public function getAll(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        return $this->cache = $this->parse($this->scopeConfig->getValue(self::XML_PATH_DISABLED_TOOLS));
    }

    /**
     * @param string $toolName
     * @return bool
     */
    public function isDisabled(string $toolName): bool
    {
        return in_array($toolName, $this->getAll(), true);
    }

    /**
     * Adds or removes a tool in the turned-off list, reading the stored list under a lock so that overlapping
     * changes do not overwrite each other.
     *
     * @param string $toolName
     * @param bool $disabled
     * @return bool Whether the list changed
     * @throws ToolListBusyException
     */
    public function setDisabled(string $toolName, bool $disabled): bool
    {
        if (!$this->lockManager->lock(self::LOCK_NAME, 10)) {
            throw new ToolListBusyException(__('The list of turned-off tools is being changed. Try again.'));
        }

        try {
            $current = $this->parse($this->readStored());
            $updated = $disabled
                ? array_merge($current, [$toolName])
                : array_values(array_diff($current, [$toolName]));
            $updated = array_values(array_unique($updated));

            if ($updated === $current) {
                $this->cache = $current;
                return false;
            }

            $this->configWriter->save(self::XML_PATH_DISABLED_TOOLS, implode("\n", $updated));
            $this->cacheTypeList->cleanType('config');
            $this->cache = $updated;
            return true;
        } finally {
            $this->lockManager->unlock(self::LOCK_NAME);
        }
    }

    /**
     * @return mixed
     */
    private function readStored(): mixed
    {
        $connection = $this->resourceConnection->getConnection();
        return $connection->fetchOne(
            $connection->select()
                ->from($this->resourceConnection->getTableName('core_config_data'), 'value')
                ->where('scope = ?', 'default')
                ->where('scope_id = ?', 0)
                ->where('path = ?', self::XML_PATH_DISABLED_TOOLS)
        );
    }

    /**
     * @param mixed $raw
     * @return array<int, string>
     */
    private function parse(mixed $raw): array
    {
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        $names = [];
        foreach (preg_split('/\r\n|\r|\n/', $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') {
                $names[] = $line;
            }
        }

        return array_values(array_unique($names));
    }
}
