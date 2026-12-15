<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Tool\Result;

/**
 * The paging arguments of a list tool and the paging fields of its result. Pair with the `Pagination` schema
 * preset, which bounds `page_size`; this class only applies the defaults.
 */
final class Paging
{
    public const DEFAULT_PAGE = 1;
    public const DEFAULT_PAGE_SIZE = 50;

    /**
     * @param int $page
     * @param int $pageSize
     * @param bool $countOnly
     */
    private function __construct(
        public readonly int $page,
        public readonly int $pageSize,
        public readonly bool $countOnly
    ) {
    }

    /**
     * @param array<string, mixed> $arguments Tool arguments that passed the schema.
     * @return self
     */
    public static function fromArguments(array $arguments): self
    {
        $page = $arguments['page'] ?? null;
        $pageSize = $arguments['page_size'] ?? null;

        return new self(
            is_numeric($page) ? max(1, (int) $page) : self::DEFAULT_PAGE,
            is_numeric($pageSize) ? max(1, (int) $pageSize) : self::DEFAULT_PAGE_SIZE,
            ($arguments['count_only'] ?? false) === true
        );
    }

    /**
     * @return int Rows to skip.
     */
    public function offset(): int
    {
        return ($this->page - 1) * $this->pageSize;
    }

    /**
     * @param int $totalCount Matching records, whatever the page.
     * @return array{page: int, page_size: int, total_count: int}
     */
    public function fields(int $totalCount): array
    {
        return ['page' => $this->page, 'page_size' => $this->pageSize, 'total_count' => $totalCount];
    }
}
