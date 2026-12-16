<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Ui\Component\Listing\Column;

use JsonException;
use Magento\Framework\Escaper;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;

/**
 * Renders `diff_json` of a change as one "record — field: old → new" line per changed value.
 */
class ChangeLines extends Column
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
            $item[$name] = implode('<br>', $this->lines($item[$name] ?? null));
        }
        unset($item);

        return $dataSource;
    }

    /**
     * @param mixed $json
     * @return string[] Escaped lines.
     */
    private function lines(mixed $json): array
    {
        try {
            $diff = is_string($json) ? json_decode($json, true, 512, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            return [];
        }
        $lines = [];
        foreach (is_array($diff) ? $diff : [] as $change) {
            if (!is_array($change)) {
                continue;
            }
            $lines[] = HtmlEscape::toString($this->escaper->escapeHtml(sprintf(
                '%s — %s: %s → %s',
                $this->text($change['record'] ?? ''),
                $this->text($change['field'] ?? ''),
                $this->text($change['old'] ?? ''),
                $this->text($change['new'] ?? '')
            )));
        }

        return $lines;
    }

    /**
     * @param mixed $value
     * @return string
     */
    private function text(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }
        if (is_scalar($value)) {
            return (string) $value;
        }

        return $value === null ? '' : (string) json_encode($value);
    }
}
