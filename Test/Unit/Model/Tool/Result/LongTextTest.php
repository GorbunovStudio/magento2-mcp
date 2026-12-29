<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Model\Tool\Result;

use Magebit\Mcp\Model\Tool\Result\LongText;
use PHPUnit\Framework\TestCase;

class LongTextTest extends TestCase
{
    public function testShortValueIsReturnedWhole(): void
    {
        self::assertSame(['value' => 'abc'], LongText::part('abc', 'summary'));
    }

    public function testCapsAre200ForSummaryAnd4000ForFull(): void
    {
        self::assertSame(200, LongText::cap('summary'));
        self::assertSame(4000, LongText::cap('full'));
        self::assertSame(200, LongText::cap('anything else'));
    }

    public function testSummaryCutsAt200CharactersAndSaysWhereToContinue(): void
    {
        $part = LongText::part(str_repeat('a', 500), 'summary');

        self::assertSame(str_repeat('a', 200), $part['value']);
        self::assertSame(500, $part['length'] ?? null);
        self::assertSame(200, $part['next_offset'] ?? null);
    }

    public function testValueExactlyAtTheCapIsNotCut(): void
    {
        self::assertSame(['value' => str_repeat('a', 200)], LongText::part(str_repeat('a', 200), 'summary'));
    }

    public function testNineThousandCharactersAreReadInThreeParts(): void
    {
        $text = str_repeat('x', 4000) . str_repeat('y', 4000) . str_repeat('z', 1000);

        $first = LongText::part($text, 'full');
        self::assertSame(str_repeat('x', 4000), $first['value']);
        self::assertSame(9000, $first['length'] ?? null);
        self::assertSame(4000, $first['next_offset'] ?? null);

        $second = LongText::part($text, 'full', 4000);
        self::assertSame(str_repeat('y', 4000), $second['value']);
        self::assertSame(9000, $second['length'] ?? null);
        self::assertSame(8000, $second['next_offset'] ?? null);

        $last = LongText::part($text, 'full', 8000);
        self::assertSame(str_repeat('z', 1000), $last['value']);
        self::assertSame(9000, $last['length'] ?? null);
        self::assertArrayNotHasKey('next_offset', $last);
    }

    public function testOffsetsCountCharactersNotBytes(): void
    {
        $part = LongText::part(str_repeat('é', 300), 'summary');

        self::assertSame(str_repeat('é', 200), $part['value']);
        self::assertSame(300, $part['length'] ?? null);
    }
}
