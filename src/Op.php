<?php

declare(strict_types=1);

namespace QuillDelta;

/**
 * One operation is an array: ['insert' => ...], ['retain' => ...] or
 * ['delete' => n], maybe with 'attributes'. Lengths count UTF-16 code units,
 * as in JavaScript: "😀" has length 2.
 */
final class Op
{
    /**
     * The length of an op: characters inserted, retained or deleted; 1 for an embed.
     *
     * @param array<string, mixed> $op
     */
    public static function length(array $op): int|float
    {
        $delete = $op['delete'] ?? null;
        if (is_int($delete) || is_float($delete)) {
            return $delete;
        }
        $retain = $op['retain'] ?? null;
        if (is_int($retain) || is_float($retain)) {
            return $retain;
        }
        if (Js::isObject($retain)) {
            return 1;
        }
        $insert = $op['insert'] ?? null;
        return is_string($insert) ? Js::u16len($insert) : 1;
    }
}
