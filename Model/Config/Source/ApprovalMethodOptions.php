<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Config\Source;

use Magebit\Mcp\Model\Auth\ApprovalMethod;
use Magento\Framework\Data\OptionSourceInterface;

/**
 * Labels of the approval methods for the Admin grids and forms.
 */
class ApprovalMethodOptions implements OptionSourceInterface
{
    /**
     * @return array
     * @phpstan-return list<array{value: string, label: string}>
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => ApprovalMethod::PAGE->value, 'label' => (string) __('On the page')],
            ['value' => ApprovalMethod::CHAT->value, 'label' => (string) __('In the chat')],
        ];
    }

    /**
     * The same labels for the forms where a person chooses; the default comes first.
     *
     * @return array
     * @phpstan-return list<array{value: string, label: string}>
     */
    public function toChoiceArray(): array
    {
        $options = $this->toOptionArray();
        $options[0]['label'] = (string) __('On the page (recommended)');

        return $options;
    }

    /**
     * @return string
     */
    // phpcs:ignore Magento2.Functions.StaticFunction
    public static function getNote(): string
    {
        return (string) __(
            'Use the chat only when your app does not show the page. The assistant can then apply a change without '
            . 'asking you.'
        );
    }
}
