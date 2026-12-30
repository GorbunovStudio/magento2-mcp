<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Tool\Change;

use Magebit\Mcp\Api\LoggerInterface;
use Magebit\Mcp\Api\ToolInterface;
use Magebit\Mcp\Api\ToolResultInterface;
use Magebit\Mcp\Exception\ChangeRefusedException;
use Magebit\Mcp\Model\Auth\ApprovalMethod;
use Magebit\Mcp\Model\Auth\AuthenticatedContext;
use Magebit\Mcp\Model\Auth\AuthenticatedContextProvider;
use Magebit\Mcp\Model\Change\ChangeApplier;
use Magebit\Mcp\Model\Change\ChangeRowReader;
use Magebit\Mcp\Model\Change\ChangeStatus;
use Magebit\Mcp\Model\ResourceModel\Change as ChangeResource;
use Magebit\Mcp\Model\Tool\Schema\Builder\StringBuilder;
use Magebit\Mcp\Model\Tool\Schema\Schema;
use Magebit\Mcp\Model\Tool\StructuredToolResult;
use Magebit\Mcp\Model\Tool\WriteMode;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Throwable;

/**
 * MCP tool `change_decide`: the call behind the buttons of the approval page. The approval code, which only the page
 * receives, finds the change. Refusals are results with a status, because clients do not all pass errors to a page.
 */
class Decide implements ToolInterface
{
    public const TOOL_NAME = 'change.decide';
    public const ACL_RESOURCE = 'Magebit_Mcp::tool_change_apply';
    private const APPLY = 'apply';
    private const CANCEL = 'cancel';
    private const STATUS = 'status';

    /**
     * @param AuthenticatedContextProvider $contextProvider
     * @param ChangeApplier $applier
     * @param ChangeResource $resource
     * @param ChangeRowReader $rowReader
     * @param DateTime $dateTime
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly AuthenticatedContextProvider $contextProvider,
        private readonly ChangeApplier $applier,
        private readonly ChangeResource $resource,
        private readonly ChangeRowReader $rowReader,
        private readonly DateTime $dateTime,
        private readonly LoggerInterface $logger
    ) {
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
        return 'Apply Approved Changes';
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return 'Used only by the approval page, to apply or cancel the change it shows.';
    }

    /**
     * @inheritDoc
     */
    public function getInputSchema(): array
    {
        return Schema::object()
            ->string('approval_code', fn (StringBuilder $s) => $s->minLength(1)->maxLength(128)->required())
            ->string('decision', fn (StringBuilder $s) => $s
                ->enum([self::APPLY, self::CANCEL, self::STATUS])
                ->required())
            ->toArray();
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
     * @inheritDoc
     */
    public function execute(array $arguments): ToolResultInterface
    {
        $code = $arguments['approval_code'] ?? null;
        $row = is_string($code) ? $this->resource->fetchByApprovalCode($code) : null;
        if ($row === null) {
            return $this->result(
                ChangeStatus::UNKNOWN,
                (string) __('The store does not know this change, or its preview expired. Ask for the change again.')
            );
        }
        $audit = array_intersect_key($row, ['change_id' => true, 'entity_type' => true, 'entity_id' => true]);
        try {
            [$status, $message] = $this->decide($this->contextProvider->get(), $row, $arguments['decision'] ?? null);
        } catch (ChangeRefusedException $e) {
            [$status, $message] = [$e->status, $e->getMessage()];
            if ($status === ChangeStatus::OUTDATED) {
                // The page can be opened again, and must not offer this change once more.
                $this->cancel($row);
            }
        } catch (Throwable $e) {
            $this->logger->error('Applying an MCP change failed.', ['exception' => $e] + $audit);
            [$status, $message] = [
                ChangeStatus::FAILED,
                (string) __('The store could not apply the change. Try again in a moment.'),
            ];
        }

        return $this->result($status, $message, $audit);
    }

    /**
     * @param AuthenticatedContext $context
     * @param array $row
     * @phpstan-param array<string, mixed> $row
     * @param mixed $decision
     * @return array
     * @phpstan-return array{0: ChangeStatus, 1: string}
     * @throws ChangeRefusedException
     */
    private function decide(AuthenticatedContext $context, array $row, mixed $decision): array
    {
        if ($decision === self::APPLY) {
            $this->applier->apply($context, $row, ApprovalMethod::PAGE);

            return [ChangeStatus::APPLIED, (string) __('Done. The change was applied.')];
        }
        $this->applier->assertAccess($context, $row, ApprovalMethod::PAGE);
        if ($decision === self::CANCEL) {
            $this->cancel($row);
            // Read again: an approval that ran at the same time wins, and the page must say so.
            $row = $this->resource->fetch($this->rowReader->int($row, 'change_id')) ?? $row;
        }
        $this->applier->assertCanApprove($context, $row);

        return [ChangeStatus::WAITING, (string) __('This change waits for your approval.')];
    }

    /**
     * @param array $row
     * @phpstan-param array<string, mixed> $row
     * @return void
     */
    private function cancel(array $row): void
    {
        $this->resource->cancel($this->rowReader->int($row, 'change_id'), $this->dateTime->gmtDate('Y-m-d H:i:s'));
    }

    /**
     * @param ChangeStatus $status
     * @param string $message
     * @param array $audit
     * @phpstan-param array<string, mixed> $audit
     * @return ToolResultInterface
     */
    private function result(ChangeStatus $status, string $message, array $audit = []): ToolResultInterface
    {
        return new StructuredToolResult(['status' => $status->value, 'message' => $message], [], $audit);
    }
}
