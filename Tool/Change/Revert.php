<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Tool\Change;

use Magebit\Mcp\Api\Data\PreparedChange;
use Magebit\Mcp\Exception\ChangeRefusedException;
use Magebit\Mcp\Model\Auth\AuthenticatedContextProvider;
use Magebit\Mcp\Model\Change\ChangeApplier;
use Magebit\Mcp\Model\Change\ChangeFlow;
use Magebit\Mcp\Model\Change\ChangePlanner;
use Magebit\Mcp\Model\Change\ChangeRowReader;
use Magebit\Mcp\Model\Change\ChangeStatus;
use Magebit\Mcp\Model\ResourceModel\Change as ChangeResource;
use Magebit\Mcp\Model\Tool\Schema\Builder\IntegerBuilder;
use Magebit\Mcp\Model\Tool\Schema\Builder\ObjectBuilder;
use Magebit\Mcp\Model\Tool\Schema\Schema;

/**
 * MCP tool `change_revert`: requests restoring the before state of an applied change, with the same approval as any
 * other change.
 */
class Revert extends AbstractChangeTool
{
    public const TOOL_NAME = 'change.revert';
    public const ACL_RESOURCE = 'Magebit_Mcp::tool_change_revert';

    /**
     * @param ChangeFlow $changeFlow
     * @param AuthenticatedContextProvider $contextProvider
     * @param ChangeApplier $applier
     * @param ChangeResource $resource
     * @param ChangeRowReader $rowReader
     */
    public function __construct(
        ChangeFlow $changeFlow,
        private readonly AuthenticatedContextProvider $contextProvider,
        private readonly ChangeApplier $applier,
        private readonly ChangeResource $resource,
        private readonly ChangeRowReader $rowReader
    ) {
        parent::__construct($changeFlow);
    }

    /**
     * @inheritDoc
     */
    public function getName(): string
    {
        return self::TOOL_NAME;
    }

    /**
     * @inheritDoc
     */
    public function getTitle(): string
    {
        return 'Undo a Change';
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return 'Undo one applied change. Use this for every undo; never request the old value as a new change. Take '
            . 'change_id from the result of that change and do not ask the user for it. Call it once as soon as the '
            . 'user asks. The store shows the user what will be restored and asks for the approval. Report the undo '
            . 'as done only when its status is `applied`. It is refused for a change that cannot be undone, an undo, '
            . 'a change that was already undone and one whose records changed since.';
    }

    /**
     * @inheritDoc
     */
    public function getAclResource(): string
    {
        return self::ACL_RESOURCE;
    }

    /**
     * @inheritDoc
     */
    protected function getArgumentsSchema(): ObjectBuilder
    {
        return Schema::object()
            ->integer('change_id', fn (IntegerBuilder $i) => $i
                ->minimum(1)
                ->description('The change_id of the applied change to undo.')
                ->required());
    }

    /**
     * @inheritDoc
     */
    public function getContextualAclResources(array $arguments): array
    {
        return [...parent::getContextualAclResources($arguments), ...$this->rowReader->aclResources($arguments)];
    }

    /**
     * @inheritDoc
     */
    public function prepare(array $arguments): PreparedChange
    {
        $changeId = $arguments['change_id'] ?? null;
        $original = is_int($changeId) ? $this->resource->fetch($changeId) : null;
        if (!is_int($changeId)
            || $original === null
            || $this->rowReader->stringOrNull($original, 'applied_at') === null
        ) {
            throw new ChangeRefusedException(__('Unknown or not applied change ID.'), ChangeStatus::UNKNOWN);
        }
        $this->applier->assertToolOffered($this->contextProvider->get(), $this->rowReader->string($original, 'tool'));
        if ($this->rowReader->intOrNull($original, 'reverts_change_id') !== null) {
            throw new ChangeRefusedException(__('%1', ChangePlanner::REVERT_OF_REVERT));
        }
        $revertId = $this->resource->findAppliedRevertId($changeId);
        if ($revertId !== null) {
            throw new ChangeRefusedException(__('Change #%1 was already undone by change #%2.', $changeId, $revertId));
        }
        $revertRefusal = $this->rowReader->stringOrNull($original, 'revert_refusal');
        if ($revertRefusal !== null) {
            throw new ChangeRefusedException(__('%1', $revertRefusal));
        }

        return new PreparedChange(
            $this->rowReader->string($original, 'entity_type'),
            $this->rowReader->int($original, 'entity_id'),
            $this->rowReader->decode($original['payload_json'] ?? null),
            $changeId
        );
    }
}
