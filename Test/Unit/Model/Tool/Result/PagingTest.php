<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Model\Tool\Result;

use Magebit\Mcp\Model\Tool\Result\Paging;
use PHPUnit\Framework\TestCase;

class PagingTest extends TestCase
{
    public function testDefaultsAreFirstPageOfFifty(): void
    {
        $paging = Paging::fromArguments([]);

        self::assertSame(1, $paging->page);
        self::assertSame(50, $paging->pageSize);
        self::assertFalse($paging->countOnly);
        self::assertSame(0, $paging->offset());
    }

    public function testSecondPageOfFiftySkipsFiftyRows(): void
    {
        $paging = Paging::fromArguments(['page' => 2, 'page_size' => 50]);

        self::assertSame(50, $paging->offset());
        self::assertSame(
            ['page' => 2, 'page_size' => 50, 'total_count' => 130],
            $paging->fields(130)
        );
    }

    public function testCountOnlyIsReadAsABoolean(): void
    {
        self::assertTrue(Paging::fromArguments(['count_only' => true])->countOnly);
        self::assertFalse(Paging::fromArguments(['count_only' => false])->countOnly);
    }
}
