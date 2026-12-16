<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Change;

use InvalidArgumentException;
use LogicException;
use Magebit\Mcp\Api\ChangeHandlerInterface;

/**
 * The change handlers that modules register in di.xml, keyed by entity type.
 */
class ChangeHandlerPool
{
    /**
     * @param array<string, ChangeHandlerInterface> $handlers
     */
    public function __construct(private readonly array $handlers = [])
    {
        foreach ($handlers as $entityType => $handler) {
            if (!$handler instanceof ChangeHandlerInterface) {
                throw new InvalidArgumentException(sprintf(
                    'MCP change handler "%s" must implement %s, got %s.',
                    (string) $entityType,
                    ChangeHandlerInterface::class,
                    get_debug_type($handler)
                ));
            }
        }
    }

    /**
     * @param string $entityType
     * @return ChangeHandlerInterface
     * @throws LogicException
     */
    public function get(string $entityType): ChangeHandlerInterface
    {
        if (!isset($this->handlers[$entityType])) {
            throw new LogicException(sprintf('No MCP change handler is registered for "%s".', $entityType));
        }
        return $this->handlers[$entityType];
    }
}
