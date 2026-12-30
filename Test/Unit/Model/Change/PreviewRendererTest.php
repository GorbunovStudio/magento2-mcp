<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Model\Change;

use Magebit\Mcp\Api\Data\ChangePreview;
use Magebit\Mcp\Model\Change\PreviewRenderer;
use PHPUnit\Framework\TestCase;

class PreviewRendererTest extends TestCase
{
    /**
     * @param list<array{text: string, records?: list<string>}> $effects
     */
    private function render(array $effects, string $subject = 'Anna Smith, Petsies'): string
    {
        return (new PreviewRenderer())->render(new ChangePreview(
            'Change the email of order #1?',
            $subject,
            'Change email',
            [['label' => 'Order email', 'old' => 'anna_old@example.com', 'new' => 'new@example.com']],
            'What else changes',
            $effects,
            'Nobody gets an email. You cannot undo this change.',
            [],
            []
        ));
    }

    public function testWithoutEffects(): void
    {
        self::assertSame(
            "**Change the email of order \\#1?**\n\nAnna Smith, Petsies\n\n"
            . "- Order email: anna_old@example.com → new@example.com\n\n"
            . 'Nobody gets an email. You cannot undo this change.',
            $this->render([])
        );
    }

    public function testListsFiveRecords(): void
    {
        self::assertStringContainsString(
            "**What else changes**\n\n- The sign-in email changes.\n- 5 other orders: 1, 2, 3, 4, 5\n\n",
            $this->render([
                ['text' => 'The sign-in email changes.'],
                ['text' => '5 other orders', 'records' => ['1', '2', '3', '4', '5']],
            ])
        );
    }

    public function testShortensALongerList(): void
    {
        self::assertStringContainsString(
            "- 6 other orders: 1, 2, 3, 4, 5 and 1 more\n",
            $this->render([['text' => '6 other orders', 'records' => ['1', '2', '3', '4', '5', '6']]])
        );
    }

    public function testShowsMarkdownAndHtmlOfCustomerValuesAsWritten(): void
    {
        self::assertStringContainsString(
            '\\*\\*Anna\\*\\* \\[link\\](https://x) \\<b\\> \\_i\\_ \\# Title',
            $this->render([], "**Anna** [link](https://x) <b> _i_\n# Title")
        );
    }
}
