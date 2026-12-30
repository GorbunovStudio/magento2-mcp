<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Api\Data;

/**
 * Everything people and the assistant see about a pending change. The texts are written for staff: complete sentences
 * or labels, never field names or internal IDs. The approval page and the preview in the chat show the same texts.
 */
class ChangePreview
{
    /**
     * @param string $title The action as a question.
     * @param string $subject What identifies the record, such as the customer's name, store and status.
     * @param string $applyLabel The button that applies the change.
     * @param array $changes What the user asked to change.
     * @phpstan-param list<array{label: string, old: string, new: string}> $changes
     * @param string $effectsTitle
     * @param array $effects What else happens. `records` lists names such as order numbers; the text gives their total.
     * @phpstan-param list<array{text: string, records?: list<string>}> $effects
     * @param string $notice Who gets an email and, except on an undo, whether the change can be undone.
     * @param array $target The assistant's data about the record, such as `order` or `customer`.
     * @phpstan-param array<string, mixed> $target
     * @param array $data The assistant's data about the change: `changes`, and an outcome where there are several.
     * @phpstan-param array<string, mixed> $data
     * @param string[] $emailsSentTo
     * @phpstan-param list<string> $emailsSentTo
     */
    public function __construct(
        public readonly string $title,
        public readonly string $subject,
        public readonly string $applyLabel,
        public readonly array $changes,
        public readonly string $effectsTitle,
        public readonly array $effects,
        public readonly string $notice,
        public readonly array $target,
        public readonly array $data,
        public readonly array $emailsSentTo = []
    ) {
    }
}
