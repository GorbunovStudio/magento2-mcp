<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Ui\Component\Listing\Column;

use Magento\Framework\Escaper;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;

/**
 * Renders whether a change is reversible, was reverted by another change, or reverts one.
 */
class RevertState extends Column
{
    /**
     * @param ContextInterface $context
     * @param UiComponentFactory $uiComponentFactory
     * @param Escaper $escaper
     * @param array<string, mixed> $components
     * @param array<string, mixed> $data
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly Escaper $escaper,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    /**
     * @param array{data?: array{items?: array<int, array<string, mixed>>}} $dataSource
     * @return array<string, mixed>
     */
    public function prepareDataSource(array $dataSource): array
    {
        if (!isset($dataSource['data']['items'])) {
            return $dataSource;
        }
        $name = $this->getName();
        foreach ($dataSource['data']['items'] as &$item) {
            $item[$name] = HtmlEscape::toString($this->escaper->escapeHtml($this->label($item)));
        }
        unset($item);

        return $dataSource;
    }

    /**
     * @param array<string, mixed> $item
     * @return string
     */
    private function label(array $item): string
    {
        $reverts = $item['reverts_change_id'] ?? null;
        if (is_scalar($reverts) && (int) $reverts > 0) {
            return (string) __('Reverts #%1', (int) $reverts);
        }
        $revertedBy = $item['reverted_by_change_id'] ?? null;
        if (is_scalar($revertedBy) && (int) $revertedBy > 0) {
            return (string) __('Reverted by #%1', (int) $revertedBy);
        }
        $refusal = $item['revert_refusal'] ?? null;
        if (is_string($refusal) && $refusal !== '') {
            return (string) __('Not reversible: %1', $refusal);
        }

        return (string) __('Reversible');
    }
}
