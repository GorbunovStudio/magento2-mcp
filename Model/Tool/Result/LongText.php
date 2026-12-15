<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Tool\Result;

/**
 * Cuts a text value to the cap of the detail level and says where to continue, so no result carries an unbounded
 * string. Lengths and offsets count characters.
 */
final class LongText
{
    public const DETAIL_SUMMARY = 'summary';
    public const DETAIL_FULL = 'full';
    public const SUMMARY_CAP = 200;
    public const FULL_CAP = 4000;

    /**
     * @param string $detail `summary` or `full`; anything else counts as `summary`.
     * @return int
     */
    public static function cap(string $detail): int
    {
        return $detail === self::DETAIL_FULL ? self::FULL_CAP : self::SUMMARY_CAP;
    }

    /**
     * @param string $value
     * @param string $detail
     * @param int $offset Character to start from, to read the next part of a long value.
     * @return array{value: string, length?: int, next_offset?: int} `length` and `next_offset` are given when the
     *         value is read in parts: `length` of the whole text from any non-zero offset or a cut, and
     *         `next_offset` only while text is left.
     */
    public static function part(string $value, string $detail, int $offset = 0): array
    {
        $length = mb_strlen($value);
        $offset = max(0, $offset);
        $cap = self::cap($detail);
        $end = $offset + $cap;
        if ($offset === 0 && $length <= $cap) {
            return ['value' => $value];
        }

        $part = ['value' => mb_substr($value, $offset, $cap), 'length' => $length];
        if ($end < $length) {
            $part['next_offset'] = $end;
        }
        return $part;
    }
}
