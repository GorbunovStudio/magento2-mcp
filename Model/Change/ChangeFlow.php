<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Change;

use JsonException;
use Magebit\Mcp\Api\ChangePlannerInterface;
use Magebit\Mcp\Api\ChangeToolInterface;
use Magebit\Mcp\Api\Data\PlannedChange;
use Magebit\Mcp\Api\Data\PreparedChange;
use Magebit\Mcp\Api\ToolResultInterface;
use Magebit\Mcp\Exception\ChangeRefusedException;
use Magebit\Mcp\Model\Auth\ApprovalMethod;
use Magebit\Mcp\Model\Auth\AuthenticatedContextProvider;
use Magebit\Mcp\Model\ResourceModel\Change as ChangeResource;
use Magebit\Mcp\Model\Tool\StructuredToolResult;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Validation\ValidationException;

/**
 * What every change tool does with a call: save the change and ask for the approval, or apply a change that the user
 * approved in the chat.
 */
class ChangeFlow
{
    public const PAGE_META_KEY = 'magebit-mcp/change';
    public const APPROVED_CHANGE_ID = 'approved_change_id';

    /**
     * @param AuthenticatedContextProvider $contextProvider
     * @param ChangePlannerInterface $planner
     * @param ChangeApplier $applier
     * @param ChangeResource $resource
     * @param ChangeRowReader $rowReader
     * @param PreviewRenderer $previewRenderer
     */
    public function __construct(
        private readonly AuthenticatedContextProvider $contextProvider,
        private readonly ChangePlannerInterface $planner,
        private readonly ChangeApplier $applier,
        private readonly ChangeResource $resource,
        private readonly ChangeRowReader $rowReader,
        private readonly PreviewRenderer $previewRenderer
    ) {
    }

    /**
     * @param ChangeToolInterface $tool
     * @param array $arguments
     * @phpstan-param array<string, mixed> $arguments
     * @return ToolResultInterface
     * @throws LocalizedException
     * @throws JsonException
     */
    public function execute(ChangeToolInterface $tool, array $arguments): ToolResultInterface
    {
        $approvedId = $arguments[self::APPROVED_CHANGE_ID] ?? null;
        unset($arguments[self::APPROVED_CHANGE_ID]);

        return $approvedId === null
            ? $this->request($tool, $arguments)
            : $this->applyApprovedInChat($tool, is_int($approvedId) ? $approvedId : 0, $arguments);
    }

    /**
     * @param ChangeToolInterface $tool
     * @param array $arguments
     * @phpstan-param array<string, mixed> $arguments
     * @return ToolResultInterface
     * @throws LocalizedException
     * @throws JsonException
     */
    private function request(ChangeToolInterface $tool, array $arguments): ToolResultInterface
    {
        $change = $tool->prepare($arguments);
        if ($change->errors !== []) {
            return $this->invalid($change);
        }
        try {
            $planned = $this->planner->plan($tool, $change, $arguments);
        } catch (ValidationException $e) {
            return $this->invalid(PreparedChange::refusedBy($e));
        }

        $audit = [
            'change_id' => $planned->changeId,
            'entity_type' => $change->entityType,
            'entity_id' => $change->entityId,
        ];
        $wireName = str_replace('.', '_', $tool->getName());
        if ($planned->approvalCode !== null) {
            return new StructuredToolResult(
                $this->data($planned, $wireName, 'waiting_for_user', 'Nothing has changed yet. The user reviews and '
                    . 'applies this on the page above. Reply with one short sentence saying so, and do not repeat the '
                    . 'changes. If the user says that no page appeared, tell them to disconnect and connect the store '
                    . 'again, choose "In the chat" under "Confirm changes" on the consent page, then ask for the '
                    . 'change again.'),
                [self::PAGE_META_KEY => $this->pageContent($planned, $planned->approvalCode)],
                $audit
            );
        }

        return StructuredToolResult::withTextCopy(
            $this->data(
                $planned,
                $wireName,
                'needs_approval_in_chat',
                sprintf(
                    'Nothing has changed yet. Show preview_text to the user as written and ask whether to apply it. '
                    . 'Only if they agree, call %s again with the same arguments and %s: %d.',
                    $wireName,
                    self::APPROVED_CHANGE_ID,
                    $planned->changeId
                )
            ) + ['preview_text' => $this->previewRenderer->render($planned->preview)],
            $audit
        );
    }

    /**
     * Magento cannot prove that the user agreed; a person allowed this method for the connection. The change applied
     * is the saved one, so `prepare()` does not run again.
     *
     * @param ChangeToolInterface $tool
     * @param int $changeId
     * @param array $arguments
     * @phpstan-param array<string, mixed> $arguments
     * @return ToolResultInterface
     * @throws ChangeRefusedException
     * @throws JsonException
     */
    private function applyApprovedInChat(
        ChangeToolInterface $tool,
        int $changeId,
        array $arguments
    ): ToolResultInterface {
        $context = $this->contextProvider->get();
        if ($context->token->getApprovalMethod() !== ApprovalMethod::CHAT) {
            throw new ChangeRefusedException(
                __(
                    'On this connection the user approves changes on the page. Call the tool without %1.',
                    self::APPROVED_CHANGE_ID
                )
            );
        }
        $row = $this->resource->fetch($changeId);
        if ($row === null) {
            throw new ChangeRefusedException(__('Unknown change ID.'), ChangeStatus::UNKNOWN);
        }
        $this->applier->assertAccess($context, $row, ApprovalMethod::CHAT);
        if ($this->rowReader->string($row, 'tool') !== $tool->getName()
            || $this->sorted($arguments) !== $this->sorted($this->rowReader->decode($row['arguments_json'] ?? null))
        ) {
            throw new ChangeRefusedException(
                __('The user approved another change. Call the tool with the arguments of the preview.')
            );
        }
        $this->applier->apply($context, $row, ApprovalMethod::CHAT);

        return StructuredToolResult::withTextCopy(
            [
                'status' => ChangeStatus::APPLIED->value,
                'change_id' => $changeId,
                'can_undo' => $this->rowReader->stringOrNull($row, 'revert_refusal') === null,
            ],
            [
                'change_id' => $changeId,
                'entity_type' => $this->rowReader->string($row, 'entity_type'),
                'entity_id' => $this->rowReader->int($row, 'entity_id'),
            ]
        );
    }

    /**
     * @param PreparedChange $change
     * @return ToolResultInterface
     * @throws JsonException
     */
    private function invalid(PreparedChange $change): ToolResultInterface
    {
        $data = ['status' => 'invalid', 'errors' => $change->errors];

        return $this->contextProvider->get()->token->getApprovalMethod() === ApprovalMethod::CHAT
            ? StructuredToolResult::withTextCopy($data)
            : new StructuredToolResult($data);
    }

    /**
     * @param PlannedChange $planned
     * @param string $action
     * @param string $status
     * @param string $instructions
     * @return array
     * @phpstan-return array<string, mixed>
     */
    private function data(PlannedChange $planned, string $action, string $status, string $instructions): array
    {
        return [
            'status' => $status,
            'change_id' => $planned->changeId,
            'expires_at' => $planned->expiresAt,
            'action' => $action,
            'emails_sent_to' => $planned->preview->emailsSentTo,
            'can_undo' => $planned->canUndo,
            'instructions' => $instructions,
        ] + $planned->preview->target + $planned->preview->data;
    }

    /**
     * @param PlannedChange $planned
     * @param string $approvalCode
     * @return array
     * @phpstan-return array<string, mixed>
     */
    private function pageContent(PlannedChange $planned, string $approvalCode): array
    {
        $preview = $planned->preview;

        return [
            'approval_code' => $approvalCode,
            'title' => $preview->title,
            'subject' => $preview->subject,
            'changes' => $preview->changes,
            'effects_title' => $preview->effectsTitle,
            'effects' => $preview->effects,
            'notice' => $preview->notice,
            'apply_label' => $preview->applyLabel,
        ];
    }

    /**
     * @param array $arguments
     * @phpstan-param array<array-key, mixed> $arguments
     * @return array
     * @phpstan-return array<array-key, mixed>
     */
    private function sorted(array $arguments): array
    {
        ksort($arguments);

        return array_map(fn (mixed $value): mixed => is_array($value) ? $this->sorted($value) : $value, $arguments);
    }
}
