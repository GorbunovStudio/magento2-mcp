<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Ui\Component\Listing\Column;

use Magebit\Mcp\Ui\Component\Listing\Column\ChangeLines;
use Magebit\Mcp\Ui\Component\Listing\Column\RevertState;
use Magento\Framework\Escaper;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use PHPUnit\Framework\TestCase;

class ChangeColumnsTest extends TestCase
{
    private function escaper(): Escaper
    {
        $escaper = $this->createMock(Escaper::class);
        $escaper->method('escapeHtml')->willReturnCallback(static fn (string $v): string => htmlspecialchars($v));

        return $escaper;
    }

    /**
     * @param array<string, mixed> $item
     */
    private function revertLabel(array $item): string
    {
        $column = new RevertState(
            $this->createMock(ContextInterface::class),
            $this->createMock(UiComponentFactory::class),
            $this->escaper(),
            [],
            ['name' => 'revert_refusal']
        );

        /** @var array{data: array{items: list<array<string, string>>}} $source */
        $source = $column->prepareDataSource(['data' => ['items' => [$item]]]);

        return $source['data']['items'][0]['revert_refusal'];
    }

    public function testRevertStates(): void
    {
        self::assertSame('Reversible', $this->revertLabel(['revert_refusal' => null]));
        self::assertSame(
            'Not reversible: Creates an account &amp; more',
            $this->revertLabel(['revert_refusal' => 'Creates an account & more'])
        );
        self::assertSame('Reverted by #12', $this->revertLabel(['revert_refusal' => null, 'reverted_by_change_id' => '12']));
        self::assertSame(
            'Reverts #10',
            $this->revertLabel(['revert_refusal' => 'x', 'reverts_change_id' => '10', 'reverted_by_change_id' => null])
        );
    }

    public function testChangeLines(): void
    {
        $column = new ChangeLines(
            $this->createMock(ContextInterface::class),
            $this->createMock(UiComponentFactory::class),
            $this->escaper(),
            [],
            ['name' => 'diff_json']
        );
        $json = json_encode([
            ['record' => 'Order 1', 'field' => 'email', 'old' => 'a@x.com', 'new' => '<b>'],
            ['record' => 'Customer 2', 'field' => 'email', 'old' => 'a@x.com', 'new' => 'b@x.com'],
            ['record' => 'Order 1', 'field' => 'guest order', 'old' => true, 'new' => false],
        ]);

        /** @var array{data: array{items: list<array<string, string>>}} $items */
        $items = $column->prepareDataSource(['data' => ['items' => [['diff_json' => $json], ['diff_json' => 'not json']]]]);

        self::assertSame(
            'Order 1 — email: a@x.com → &lt;b&gt;<br>Customer 2 — email: a@x.com → b@x.com<br>Order 1 — guest order: Yes → No',
            $items['data']['items'][0]['diff_json']
        );
        self::assertSame('', $items['data']['items'][1]['diff_json']);
    }
}
