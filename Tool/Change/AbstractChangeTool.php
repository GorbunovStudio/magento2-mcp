<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Tool\Change;

use Magebit\Mcp\Api\ChangeToolInterface;
use Magebit\Mcp\Api\ContextualAclAwareInterface;
use Magebit\Mcp\Api\ToolResultInterface;
use Magebit\Mcp\Model\Change\ChangeFlow;
use Magebit\Mcp\Model\Tool\Schema\Builder\IntegerBuilder;
use Magebit\Mcp\Model\Tool\Schema\Builder\ObjectBuilder;
use Magebit\Mcp\Model\Tool\WriteMode;

/**
 * Base of the change tools. A module writes the name, texts, arguments and `prepare()`; the call saves the change and
 * asks for the user's approval, by the connection's approval method.
 */
abstract class AbstractChangeTool implements ChangeToolInterface, ContextualAclAwareInterface
{
    /**
     * @param ChangeFlow $changeFlow
     */
    public function __construct(private readonly ChangeFlow $changeFlow)
    {
    }

    /**
     * @return ObjectBuilder The tool's own arguments.
     */
    abstract protected function getArgumentsSchema(): ObjectBuilder;

    /**
     * `tools/list` leaves `approved_change_id` out on a connection that uses the page.
     *
     * @inheritDoc
     */
    public function getInputSchema(): array
    {
        return $this->getArgumentsSchema()
            ->integer(ChangeFlow::APPROVED_CHANGE_ID, fn (IntegerBuilder $i) => $i
                ->minimum(1)
                ->description('Only after the user agreed to the preview: the change_id of that preview, with the same '
                    . 'other arguments. Leave it out to request a change.'))
            ->toArray();
    }

    /**
     * @inheritDoc
     */
    public function getWriteMode(): WriteMode
    {
        return WriteMode::WRITE;
    }

    /**
     * @inheritDoc
     */
    public function getConfirmationRequired(): bool
    {
        return true;
    }

    /**
     * The shared permission to apply approved changes. A subclass adds the Magento resources of its action.
     *
     * @inheritDoc
     */
    public function getContextualAclResources(array $arguments): array
    {
        return [Decide::ACL_RESOURCE];
    }

    /**
     * @inheritDoc
     */
    public function execute(array $arguments): ToolResultInterface
    {
        return $this->changeFlow->execute($this, $arguments);
    }
}
