<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Tool\Schema\Preset;

use Magebit\Mcp\Model\Tool\Schema\Builder\BooleanBuilder;
use Magebit\Mcp\Model\Tool\Schema\Builder\IntegerBuilder;
use Magebit\Mcp\Model\Tool\Schema\Builder\ObjectBuilder;
use Magebit\Mcp\Model\Tool\Schema\SchemaContribution;

/**
 * Produces `page` / `page_size`, and `count_only` when asked. The defaults and the result fields are in
 * {@see \Magebit\Mcp\Model\Tool\Result\Paging}.
 */
class Pagination implements SchemaContribution
{
    /**
     * @param int $maxPageSize
     * @param bool $countOnly
     */
    private function __construct(
        private readonly int $maxPageSize,
        private readonly bool $countOnly
    ) {
    }

    /**
     * @param int $maxPageSize
     * @param bool $countOnly Also declare `count_only`, to return the count without the rows.
     * @return self
     */
    public static function maxPageSize(int $maxPageSize, bool $countOnly = false): self
    {
        return new self($maxPageSize, $countOnly);
    }

    /**
     * @inheritDoc
     */
    public function applyTo(ObjectBuilder $object): void
    {
        $object
            ->integer('page', fn (IntegerBuilder $i) => $i
                ->minimum(1)
                ->description('1-based page number.')
            )
            ->integer('page_size', fn (IntegerBuilder $i) => $i
                ->minimum(1)
                ->maximum($this->maxPageSize)
                ->description(sprintf('Rows per page (capped at %d).', $this->maxPageSize))
            );
        if ($this->countOnly) {
            $object->boolean('count_only', fn (BooleanBuilder $b) => $b
                ->description('Return only total_count, without the rows.')
            );
        }
    }
}
