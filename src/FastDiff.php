<?php

declare(strict_types=1);

// This file is a PHP port of fast-diff 1.3.0 (https://github.com/jhchen/fast-diff),
// which is a cut-down copy of Neil Fraser's diff-match-patch. Both are under the
// Apache License 2.0:
//
//   Copyright 2006 Google Inc.
//   Licensed under the Apache License, Version 2.0 (the "License");
//   you may not use this file except in compliance with the License.
//   You may obtain a copy of the License at
//
//     http://www.apache.org/licenses/LICENSE-2.0
//
//   Unless required by applicable law or agreed to in writing, software
//   distributed under the License is distributed on an "AS IS" BASIS,
//   WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
//   See the License for the specific language governing permissions and
//   limitations under the License.
//
// Changed for PHP: strings are worked on "in units" (UTF-16BE, two bytes per
// UTF-16 code unit), so every index and length is the same as fast-diff's in
// JavaScript.

namespace QuillDelta;

/**
 * Text diff with the same results as the npm package fast-diff 1.3.0, which
 * Delta::diff() uses.
 */
final class FastDiff
{
    public const DELETE = -1;
    public const INSERT = 1;
    public const EQUAL = 0;

    private const MAX_DEPTH = 2000;
    private const WHITESPACE = [0x09, 0x0A, 0x0B, 0x0C, 0x0D, 0x20, 0xA0, 0x1680, 0x2000, 0x2001, 0x2002, 0x2003,
        0x2004, 0x2005, 0x2006, 0x2007, 0x2008, 0x2009, 0x200A, 0x2028, 0x2029, 0x202F, 0x205F, 0x3000, 0xFEFF];
    private const LF = 0x0A;
    private const CR = 0x0D;

    private static int $depth = 0;

    /**
     * fast-diff's diff(text1, text2, cursorPos, cleanup).
     *
     * Returns [operation, text] pairs where operation is DELETE (-1), INSERT (1)
     * or EQUAL (0). $cursorPos is an index into $text1 in UTF-16 code units, or
     * ['oldRange' => ['index' => .., 'length' => ..], 'newRange' => [...]]
     * describing the selection before and after the edit; it helps pick the
     * most likely edit.
     *
     * @return list<array{int, string}>
     */
    public static function diff(string $text1, string $text2, mixed $cursorPos = null, bool $cleanup = false): array
    {
        $result = self::diffUnits(Js::toUnits($text1), Js::toUnits($text2), $cursorPos, $cleanup);
        return array_map(static fn (array $d): array => [$d[0], Js::fromUnits($d[1])], $result);
    }

    /**
     * diff() on strings that are already in units (UTF-16BE).
     *
     * @return list<array{int, string}>
     */
    public static function diffUnits(string $text1, string $text2, mixed $cursorPos = null, bool $cleanup = false): array
    {
        self::$depth = 0;
        return self::diffMain($text1, $text2, $cursorPos, $cleanup, true);
    }

    // --- strings in units --------------------------------------------------------

    private static function len(string $s): int
    {
        return strlen($s) >> 1;
    }

    private static function unitAt(string $s, int $i): ?int
    {
        if ($i < 0 || 2 * $i >= strlen($s)) {
            return null;
        }
        return (ord($s[2 * $i]) << 8) | ord($s[2 * $i + 1]);
    }

    /** JavaScript's substring: negative indexes count as 0, swapped when reversed. */
    private static function sub(string $s, int $start, ?int $end = null): string
    {
        $n = self::len($s);
        $start = max(0, min($start, $n));
        $end = $end === null ? $n : max(0, min($end, $n));
        if ($start > $end) {
            [$start, $end] = [$end, $start];
        }
        return substr($s, 2 * $start, 2 * ($end - $start));
    }

    /** JavaScript's slice (negative indexes count from the end). */
    private static function slice(string $s, int $start, ?int $end = null): string
    {
        $n = self::len($s);
        $start = $start < 0 ? max($n + $start, 0) : min($start, $n);
        $end = $end === null ? $n : ($end < 0 ? max($n + $end, 0) : min($end, $n));
        return $start >= $end ? '' : substr($s, 2 * $start, 2 * ($end - $start));
    }

    private static function head(string $s, int $n): string
    {
        return $n <= 0 ? '' : substr($s, 0, 2 * $n);
    }

    private static function tail(string $s, int $i): string
    {
        return $i >= self::len($s) ? '' : substr($s, 2 * max(0, $i));
    }

    /** indexOf in code units. */
    private static function find(string $s, string $pattern, int $from = 0): int
    {
        if ($from > self::len($s)) {
            return -1;
        }
        $from = max(0, $from);
        if ($pattern === '') {
            return $from;
        }
        $pos = 2 * $from;
        while (($found = strpos($s, $pattern, $pos)) !== false) {
            if (($found & 1) === 0) {
                return $found >> 1;
            }
            $pos = $found + 1;
        }
        return -1;
    }

    private static function isPairStart(string $s, int $i): bool
    {
        $u = self::unitAt($s, $i);
        return $u !== null && $u >= 0xD800 && $u <= 0xDBFF;
    }

    private static function isPairEnd(string $s, int $i): bool
    {
        $u = self::unitAt($s, $i);
        return $u !== null && $u >= 0xDC00 && $u <= 0xDFFF;
    }

    // --- the algorithm, kept close to fast-diff's code ---------------------------

    /** @return list<array{int, string}> */
    private static function diffMain(
        string $text1,
        string $text2,
        mixed $cursorPos = null,
        bool $cleanup = false,
        bool $fixUnicode = false,
    ): array {
        if ($text1 === $text2) {
            return $text1 === '' ? [] : [[self::EQUAL, $text1]];
        }
        if (++self::$depth > self::MAX_DEPTH) {
            // fast-diff recurses without end on some texts that split a
            // surrogate pair (half an emoji); JavaScript throws a RangeError.
            throw new QuillDeltaException('diff() failed: maximum recursion depth exceeded');
        }
        try {
            if ($cursorPos !== null) {
                $editdiff = self::findCursorEditDiff($text1, $text2, $cursorPos);
                if ($editdiff !== null) {
                    return $editdiff;
                }
            }

            $commonlength = self::commonPrefix($text1, $text2);
            $commonprefix = self::head($text1, $commonlength);
            $text1 = self::tail($text1, $commonlength);
            $text2 = self::tail($text2, $commonlength);

            $commonlength = self::commonSuffix($text1, $text2);
            $commonsuffix = self::tail($text1, self::len($text1) - $commonlength);
            $text1 = self::head($text1, self::len($text1) - $commonlength);
            $text2 = self::head($text2, self::len($text2) - $commonlength);

            $diffs = self::compute($text1, $text2);

            if ($commonprefix !== '') {
                array_unshift($diffs, [self::EQUAL, $commonprefix]);
            }
            if ($commonsuffix !== '') {
                $diffs[] = [self::EQUAL, $commonsuffix];
            }
            self::cleanupMerge($diffs, $fixUnicode);
            if ($cleanup) {
                self::cleanupSemantic($diffs);
            }
            return $diffs;
        } finally {
            self::$depth--;
        }
    }

    /** @return list<array{int, string}> */
    private static function compute(string $text1, string $text2): array
    {
        if ($text1 === '') {
            return [[self::INSERT, $text2]];
        }
        if ($text2 === '') {
            return [[self::DELETE, $text1]];
        }
        $len1 = self::len($text1);
        $len2 = self::len($text2);
        [$longtext, $shorttext] = $len1 > $len2 ? [$text1, $text2] : [$text2, $text1];
        $i = self::find($longtext, $shorttext);
        if ($i !== -1) {
            $op = $len1 > $len2 ? self::DELETE : self::INSERT;
            return [
                [$op, self::head($longtext, $i)],
                [self::EQUAL, $shorttext],
                [$op, self::tail($longtext, $i + self::len($shorttext))],
            ];
        }
        if (self::len($shorttext) === 1) {
            return [[self::DELETE, $text1], [self::INSERT, $text2]];
        }
        $hm = self::halfMatch($text1, $text2);
        if ($hm !== null) {
            [$text1A, $text1B, $text2A, $text2B, $midCommon] = $hm;
            $diffsA = self::diffMain($text1A, $text2A);
            $diffsB = self::diffMain($text1B, $text2B);
            return [...$diffsA, [self::EQUAL, $midCommon], ...$diffsB];
        }
        return self::bisect($text1, $text2);
    }

    /** @return list<array{int, string}> */
    private static function bisect(string $text1, string $text2): array
    {
        $a = $text1 === '' ? [] : array_values(unpack('n*', $text1));
        $b = $text2 === '' ? [] : array_values(unpack('n*', $text2));
        $text1Length = count($a);
        $text2Length = count($b);
        $maxD = intdiv($text1Length + $text2Length + 1, 2);
        $vOffset = $maxD;
        $vLength = 2 * $maxD;
        $v1 = array_fill(0, $vLength, -1);
        $v2 = array_fill(0, $vLength, -1);
        $v1[$vOffset + 1] = 0;
        $v2[$vOffset + 1] = 0;
        $delta = $text1Length - $text2Length;
        $front = $delta % 2 !== 0;
        $k1start = $k1end = $k2start = $k2end = 0;
        for ($d = 0; $d < $maxD; $d++) {
            for ($k1 = -$d + $k1start; $k1 <= $d - $k1end; $k1 += 2) {
                $k1Offset = $vOffset + $k1;
                if ($k1 === -$d || ($k1 !== $d && $v1[$k1Offset - 1] < $v1[$k1Offset + 1])) {
                    $x1 = $v1[$k1Offset + 1];
                } else {
                    $x1 = $v1[$k1Offset - 1] + 1;
                }
                $y1 = $x1 - $k1;
                while ($x1 < $text1Length && $y1 < $text2Length && $a[$x1] === $b[$y1]) {
                    $x1++;
                    $y1++;
                }
                $v1[$k1Offset] = $x1;
                if ($x1 > $text1Length) {
                    $k1end += 2;
                } elseif ($y1 > $text2Length) {
                    $k1start += 2;
                } elseif ($front) {
                    $k2Offset = $vOffset + $delta - $k1;
                    if ($k2Offset >= 0 && $k2Offset < $vLength && $v2[$k2Offset] !== -1) {
                        $x2 = $text1Length - $v2[$k2Offset];
                        if ($x1 >= $x2) {
                            return self::bisectSplit($text1, $text2, $x1, $y1);
                        }
                    }
                }
            }
            for ($k2 = -$d + $k2start; $k2 <= $d - $k2end; $k2 += 2) {
                $k2Offset = $vOffset + $k2;
                if ($k2 === -$d || ($k2 !== $d && $v2[$k2Offset - 1] < $v2[$k2Offset + 1])) {
                    $x2 = $v2[$k2Offset + 1];
                } else {
                    $x2 = $v2[$k2Offset - 1] + 1;
                }
                $y2 = $x2 - $k2;
                while ($x2 < $text1Length && $y2 < $text2Length
                    && $a[$text1Length - $x2 - 1] === $b[$text2Length - $y2 - 1]) {
                    $x2++;
                    $y2++;
                }
                $v2[$k2Offset] = $x2;
                if ($x2 > $text1Length) {
                    $k2end += 2;
                } elseif ($y2 > $text2Length) {
                    $k2start += 2;
                } elseif (!$front) {
                    $k1Offset = $vOffset + $delta - $k2;
                    if ($k1Offset >= 0 && $k1Offset < $vLength && $v1[$k1Offset] !== -1) {
                        $x1 = $v1[$k1Offset];
                        $y1 = $vOffset + $x1 - $k1Offset;
                        $x2 = $text1Length - $x2;
                        if ($x1 >= $x2) {
                            return self::bisectSplit($text1, $text2, $x1, $y1);
                        }
                    }
                }
            }
        }
        return [[self::DELETE, $text1], [self::INSERT, $text2]];
    }

    /** @return list<array{int, string}> */
    private static function bisectSplit(string $text1, string $text2, int $x, int $y): array
    {
        return [
            ...self::diffMain(self::head($text1, $x), self::head($text2, $y)),
            ...self::diffMain(self::tail($text1, $x), self::tail($text2, $y)),
        ];
    }

    private static function commonPrefix(string $text1, string $text2): int
    {
        if ($text1 === '' || $text2 === '' || self::unitAt($text1, 0) !== self::unitAt($text2, 0)) {
            return 0;
        }
        $pointermin = 0;
        $pointermax = min(self::len($text1), self::len($text2));
        $pointermid = $pointermax;
        $pointerstart = 0;
        while ($pointermin < $pointermid) {
            $n = 2 * ($pointermid - $pointerstart);
            if (substr($text1, 2 * $pointerstart, $n) === substr($text2, 2 * $pointerstart, $n)) {
                $pointermin = $pointermid;
                $pointerstart = $pointermin;
            } else {
                $pointermax = $pointermid;
            }
            $pointermid = intdiv($pointermax - $pointermin, 2) + $pointermin;
        }
        if (self::isPairStart($text1, $pointermid - 1)) {
            $pointermid--;
        }
        return $pointermid;
    }

    private static function commonOverlap(string $text1, string $text2): int
    {
        $text1Length = self::len($text1);
        $text2Length = self::len($text2);
        if ($text1Length === 0 || $text2Length === 0) {
            return 0;
        }
        if ($text1Length > $text2Length) {
            $text1 = self::tail($text1, $text1Length - $text2Length);
        } elseif ($text1Length < $text2Length) {
            $text2 = self::head($text2, $text1Length);
        }
        $textLength = min($text1Length, $text2Length);
        if ($text1 === $text2) {
            return $textLength;
        }
        $best = 0;
        $length = 1;
        while (true) {
            $pattern = self::sub($text1, $textLength - $length);
            $found = self::find($text2, $pattern);
            if ($found === -1) {
                return $best;
            }
            $length += $found;
            if ($found === 0 || self::sub($text1, $textLength - $length) === self::sub($text2, 0, $length)) {
                $best = $length;
                $length++;
            }
        }
    }

    private static function commonSuffix(string $text1, string $text2): int
    {
        $len1 = self::len($text1);
        $len2 = self::len($text2);
        if ($text1 === '' || $text2 === '' || self::unitAt($text1, $len1 - 1) !== self::unitAt($text2, $len2 - 1)) {
            return 0;
        }
        $pointermin = 0;
        $pointermax = min($len1, $len2);
        $pointermid = $pointermax;
        $pointerend = 0;
        while ($pointermin < $pointermid) {
            $n = 2 * ($pointermid - $pointerend);
            if (substr($text1, 2 * ($len1 - $pointermid), $n) === substr($text2, 2 * ($len2 - $pointermid), $n)) {
                $pointermin = $pointermid;
                $pointerend = $pointermin;
            } else {
                $pointermax = $pointermid;
            }
            $pointermid = intdiv($pointermax - $pointermin, 2) + $pointermin;
        }
        if (self::isPairEnd($text1, $len1 - $pointermid)) {
            $pointermid--;
        }
        return $pointermid;
    }

    /** @return array{string, string, string, string, string}|null */
    private static function halfMatchI(string $longtext, string $shorttext, int $i): ?array
    {
        $longLength = self::len($longtext);
        $seed = self::sub($longtext, $i, $i + intdiv($longLength, 4));
        $j = -1;
        $bestCommon = '';
        $bestLongtextA = $bestLongtextB = $bestShorttextA = $bestShorttextB = '';
        while (($j = self::find($shorttext, $seed, $j + 1)) !== -1) {
            $prefixLength = self::commonPrefix(self::tail($longtext, $i), self::tail($shorttext, $j));
            $suffixLength = self::commonSuffix(self::head($longtext, $i), self::head($shorttext, $j));
            if (self::len($bestCommon) < $suffixLength + $prefixLength) {
                $bestCommon = self::sub($shorttext, $j - $suffixLength, $j) . self::sub($shorttext, $j, $j + $prefixLength);
                $bestLongtextA = self::sub($longtext, 0, $i - $suffixLength);
                $bestLongtextB = self::tail($longtext, $i + $prefixLength);
                $bestShorttextA = self::sub($shorttext, 0, $j - $suffixLength);
                $bestShorttextB = self::tail($shorttext, $j + $prefixLength);
            }
        }
        if (self::len($bestCommon) * 2 >= $longLength) {
            return [$bestLongtextA, $bestLongtextB, $bestShorttextA, $bestShorttextB, $bestCommon];
        }
        return null;
    }

    /** @return array{string, string, string, string, string}|null */
    private static function halfMatch(string $text1, string $text2): ?array
    {
        $len1 = self::len($text1);
        $len2 = self::len($text2);
        [$longtext, $shorttext] = $len1 > $len2 ? [$text1, $text2] : [$text2, $text1];
        $longLength = self::len($longtext);
        if ($longLength < 4 || self::len($shorttext) * 2 < $longLength) {
            return null;
        }
        $hm1 = self::halfMatchI($longtext, $shorttext, intdiv($longLength + 3, 4));
        $hm2 = self::halfMatchI($longtext, $shorttext, intdiv($longLength + 1, 2));
        if ($hm1 === null && $hm2 === null) {
            return null;
        }
        if ($hm2 === null) {
            $hm = $hm1;
        } elseif ($hm1 === null) {
            $hm = $hm2;
        } else {
            $hm = self::len($hm1[4]) > self::len($hm2[4]) ? $hm1 : $hm2;
        }
        if ($len1 > $len2) {
            return [$hm[0], $hm[1], $hm[2], $hm[3], $hm[4]];
        }
        return [$hm[2], $hm[3], $hm[0], $hm[1], $hm[4]];
    }

    /** @param list<array{int, string}> $diffs */
    private static function cleanupSemantic(array &$diffs): void
    {
        $changes = false;
        // fast-diff's equalities stack: its length counter can go below zero,
        // and the next pushes then land at negative indexes. A PHP array with
        // int keys copies that exactly.
        $equalities = [];
        $equalitiesLength = 0;
        $lastequality = null;
        $pointer = 0;
        $lengthInsertions1 = $lengthDeletions1 = 0;
        $lengthInsertions2 = $lengthDeletions2 = 0;
        while ($pointer < count($diffs)) {
            if ($diffs[$pointer][0] === self::EQUAL) {
                $equalities[$equalitiesLength++] = $pointer;
                $lengthInsertions1 = $lengthInsertions2;
                $lengthDeletions1 = $lengthDeletions2;
                $lengthInsertions2 = 0;
                $lengthDeletions2 = 0;
                $lastequality = $diffs[$pointer][1];
            } else {
                if ($diffs[$pointer][0] === self::INSERT) {
                    $lengthInsertions2 += self::len($diffs[$pointer][1]);
                } else {
                    $lengthDeletions2 += self::len($diffs[$pointer][1]);
                }
                if ($lastequality !== null && $lastequality !== ''
                    && self::len($lastequality) <= max($lengthInsertions1, $lengthDeletions1)
                    && self::len($lastequality) <= max($lengthInsertions2, $lengthDeletions2)) {
                    $top = $equalities[$equalitiesLength - 1] ?? null;
                    if ($top === null) {
                        throw new \TypeError('Cannot set properties of undefined');
                    }
                    array_splice($diffs, $top, 0, [[self::DELETE, $lastequality]]);
                    $diffs[$top + 1][0] = self::INSERT;
                    $equalitiesLength -= 2;
                    $pointer = $equalitiesLength > 0 ? $equalities[$equalitiesLength - 1] : -1;
                    $lengthInsertions1 = $lengthDeletions1 = 0;
                    $lengthInsertions2 = $lengthDeletions2 = 0;
                    $lastequality = null;
                    $changes = true;
                }
            }
            $pointer++;
        }

        if ($changes) {
            self::cleanupMerge($diffs);
        }
        self::cleanupSemanticLossless($diffs);

        $pointer = 1;
        while ($pointer < count($diffs)) {
            if ($diffs[$pointer - 1][0] === self::DELETE && $diffs[$pointer][0] === self::INSERT) {
                $deletion = $diffs[$pointer - 1][1];
                $insertion = $diffs[$pointer][1];
                $delLength = self::len($deletion);
                $insLength = self::len($insertion);
                $overlapLength1 = self::commonOverlap($deletion, $insertion);
                $overlapLength2 = self::commonOverlap($insertion, $deletion);
                if ($overlapLength1 >= $overlapLength2) {
                    if ($overlapLength1 >= $delLength / 2 || $overlapLength1 >= $insLength / 2) {
                        array_splice($diffs, $pointer, 0, [[self::EQUAL, self::head($insertion, $overlapLength1)]]);
                        $diffs[$pointer - 1][1] = self::head($deletion, $delLength - $overlapLength1);
                        $diffs[$pointer + 1][1] = self::tail($insertion, $overlapLength1);
                        $pointer++;
                    }
                } elseif ($overlapLength2 >= $delLength / 2 || $overlapLength2 >= $insLength / 2) {
                    array_splice($diffs, $pointer, 0, [[self::EQUAL, self::head($deletion, $overlapLength2)]]);
                    $diffs[$pointer - 1][0] = self::INSERT;
                    $diffs[$pointer - 1][1] = self::head($insertion, $insLength - $overlapLength2);
                    $diffs[$pointer + 1][0] = self::DELETE;
                    $diffs[$pointer + 1][1] = self::tail($deletion, $overlapLength2);
                    $pointer++;
                }
                $pointer++;
            }
            $pointer++;
        }
    }

    private static function isAlnum(?int $u): bool
    {
        return $u !== null && (($u >= 0x30 && $u <= 0x39) || ($u >= 0x41 && $u <= 0x5A) || ($u >= 0x61 && $u <= 0x7A));
    }

    /** /\n\r?\n$/ */
    private static function blanklineEnd(string $s): bool
    {
        $n = self::len($s);
        if ($n < 2 || self::unitAt($s, $n - 1) !== self::LF) {
            return false;
        }
        return self::unitAt($s, $n - 2) === self::LF
            || ($n >= 3 && self::unitAt($s, $n - 2) === self::CR && self::unitAt($s, $n - 3) === self::LF);
    }

    /** /^\r?\n\r?\n/ */
    private static function blanklineStart(string $s): bool
    {
        $i = 0;
        if (self::unitAt($s, $i) === self::CR) {
            $i++;
        }
        if (self::unitAt($s, $i) !== self::LF) {
            return false;
        }
        $i++;
        if (self::unitAt($s, $i) === self::CR) {
            $i++;
        }
        return self::unitAt($s, $i) === self::LF;
    }

    private static function semanticScore(string $one, string $two): int
    {
        if ($one === '' || $two === '') {
            return 6;
        }
        $char1 = self::unitAt($one, self::len($one) - 1);
        $char2 = self::unitAt($two, 0);
        $nonAlnum1 = !self::isAlnum($char1);
        $nonAlnum2 = !self::isAlnum($char2);
        $whitespace1 = $nonAlnum1 && in_array($char1, self::WHITESPACE, true);
        $whitespace2 = $nonAlnum2 && in_array($char2, self::WHITESPACE, true);
        $lineBreak1 = $whitespace1 && ($char1 === self::CR || $char1 === self::LF);
        $lineBreak2 = $whitespace2 && ($char2 === self::CR || $char2 === self::LF);
        $blankLine1 = $lineBreak1 && self::blanklineEnd($one);
        $blankLine2 = $lineBreak2 && self::blanklineStart($two);
        if ($blankLine1 || $blankLine2) {
            return 5;
        }
        if ($lineBreak1 || $lineBreak2) {
            return 4;
        }
        if ($nonAlnum1 && !$whitespace1 && $whitespace2) {
            return 3;
        }
        if ($whitespace1 || $whitespace2) {
            return 2;
        }
        if ($nonAlnum1 || $nonAlnum2) {
            return 1;
        }
        return 0;
    }

    /** @param list<array{int, string}> $diffs */
    private static function cleanupSemanticLossless(array &$diffs): void
    {
        $pointer = 1;
        while ($pointer < count($diffs) - 1) {
            if ($diffs[$pointer - 1][0] === self::EQUAL && $diffs[$pointer + 1][0] === self::EQUAL) {
                $equality1 = $diffs[$pointer - 1][1];
                $edit = $diffs[$pointer][1];
                $equality2 = $diffs[$pointer + 1][1];

                $commonOffset = self::commonSuffix($equality1, $edit);
                if ($commonOffset > 0) {
                    $commonString = self::tail($edit, self::len($edit) - $commonOffset);
                    $equality1 = self::head($equality1, self::len($equality1) - $commonOffset);
                    $edit = $commonString . self::head($edit, self::len($edit) - $commonOffset);
                    $equality2 = $commonString . $equality2;
                }

                $bestEquality1 = $equality1;
                $bestEdit = $edit;
                $bestEquality2 = $equality2;
                $bestScore = self::semanticScore($equality1, $edit) + self::semanticScore($edit, $equality2);
                while (self::head($edit, 1) === self::head($equality2, 1)) {
                    $equality1 .= self::head($edit, 1);
                    $edit = self::tail($edit, 1) . self::head($equality2, 1);
                    $equality2 = self::tail($equality2, 1);
                    $score = self::semanticScore($equality1, $edit) + self::semanticScore($edit, $equality2);
                    if ($score >= $bestScore) {
                        $bestScore = $score;
                        $bestEquality1 = $equality1;
                        $bestEdit = $edit;
                        $bestEquality2 = $equality2;
                    }
                }

                if ($diffs[$pointer - 1][1] !== $bestEquality1) {
                    if ($bestEquality1 === '') {
                        array_splice($diffs, $pointer - 1, 1);
                        $pointer--;
                    } else {
                        $diffs[$pointer - 1][1] = $bestEquality1;
                    }
                    $diffs[$pointer][1] = $bestEdit;
                    if ($bestEquality2 === '') {
                        array_splice($diffs, $pointer + 1, 1);
                        $pointer--;
                    } else {
                        $diffs[$pointer + 1][1] = $bestEquality2;
                    }
                }
            }
            $pointer++;
        }
    }

    /** @param list<array{int, string}> $diffs */
    private static function cleanupMerge(array &$diffs, bool $fixUnicode = false): void
    {
        $diffs[] = [self::EQUAL, ''];
        $pointer = 0;
        $countDelete = 0;
        $countInsert = 0;
        $textDelete = '';
        $textInsert = '';
        while ($pointer < count($diffs)) {
            if ($pointer < count($diffs) - 1 && $diffs[$pointer][1] === '') {
                array_splice($diffs, $pointer, 1);
                continue;
            }
            switch ($diffs[$pointer][0]) {
                case self::INSERT:
                    $countInsert++;
                    $textInsert .= $diffs[$pointer][1];
                    $pointer++;
                    break;
                case self::DELETE:
                    $countDelete++;
                    $textDelete .= $diffs[$pointer][1];
                    $pointer++;
                    break;
                case self::EQUAL:
                    $previousEquality = $pointer - $countInsert - $countDelete - 1;
                    if ($fixUnicode) {
                        if ($previousEquality >= 0
                            && self::isPairStart($diffs[$previousEquality][1], self::len($diffs[$previousEquality][1]) - 1)) {
                            $prevText = $diffs[$previousEquality][1];
                            $stray = self::tail($prevText, self::len($prevText) - 1);
                            $diffs[$previousEquality][1] = self::head($prevText, self::len($prevText) - 1);
                            $textDelete = $stray . $textDelete;
                            $textInsert = $stray . $textInsert;
                            if ($diffs[$previousEquality][1] === '') {
                                array_splice($diffs, $previousEquality, 1);
                                $pointer--;
                                $k = $previousEquality - 1;
                                if ($k >= 0 && $diffs[$k][0] === self::INSERT) {
                                    $countInsert++;
                                    $textInsert = $diffs[$k][1] . $textInsert;
                                    $k--;
                                }
                                if ($k >= 0 && $diffs[$k][0] === self::DELETE) {
                                    $countDelete++;
                                    $textDelete = $diffs[$k][1] . $textDelete;
                                    $k--;
                                }
                                $previousEquality = $k;
                            }
                        }
                        if (self::isPairEnd($diffs[$pointer][1], 0)) {
                            $stray = self::head($diffs[$pointer][1], 1);
                            $diffs[$pointer][1] = self::tail($diffs[$pointer][1], 1);
                            $textDelete .= $stray;
                            $textInsert .= $stray;
                        }
                    }
                    if ($pointer < count($diffs) - 1 && $diffs[$pointer][1] === '') {
                        array_splice($diffs, $pointer, 1);
                        break;
                    }
                    if ($textDelete !== '' || $textInsert !== '') {
                        if ($textDelete !== '' && $textInsert !== '') {
                            $commonlength = self::commonPrefix($textInsert, $textDelete);
                            if ($commonlength !== 0) {
                                if ($previousEquality >= 0) {
                                    $diffs[$previousEquality][1] .= self::head($textInsert, $commonlength);
                                } else {
                                    array_unshift($diffs, [self::EQUAL, self::head($textInsert, $commonlength)]);
                                    $pointer++;
                                }
                                $textInsert = self::tail($textInsert, $commonlength);
                                $textDelete = self::tail($textDelete, $commonlength);
                            }
                            $commonlength = self::commonSuffix($textInsert, $textDelete);
                            if ($commonlength !== 0) {
                                $diffs[$pointer][1] = self::tail($textInsert, self::len($textInsert) - $commonlength)
                                    . $diffs[$pointer][1];
                                $textInsert = self::head($textInsert, self::len($textInsert) - $commonlength);
                                $textDelete = self::head($textDelete, self::len($textDelete) - $commonlength);
                            }
                        }
                        $n = $countInsert + $countDelete;
                        if ($textDelete === '' && $textInsert === '') {
                            array_splice($diffs, $pointer - $n, $n);
                            $pointer -= $n;
                        } elseif ($textDelete === '') {
                            array_splice($diffs, $pointer - $n, $n, [[self::INSERT, $textInsert]]);
                            $pointer = $pointer - $n + 1;
                        } elseif ($textInsert === '') {
                            array_splice($diffs, $pointer - $n, $n, [[self::DELETE, $textDelete]]);
                            $pointer = $pointer - $n + 1;
                        } else {
                            array_splice($diffs, $pointer - $n, $n, [[self::DELETE, $textDelete], [self::INSERT, $textInsert]]);
                            $pointer = $pointer - $n + 2;
                        }
                    }
                    if ($pointer !== 0 && $diffs[$pointer - 1][0] === self::EQUAL) {
                        $diffs[$pointer - 1][1] .= $diffs[$pointer][1];
                        array_splice($diffs, $pointer, 1);
                    } else {
                        $pointer++;
                    }
                    $countInsert = 0;
                    $countDelete = 0;
                    $textDelete = '';
                    $textInsert = '';
                    break;
            }
        }
        if ($diffs[count($diffs) - 1][1] === '') {
            array_pop($diffs);
        }

        $changes = false;
        $pointer = 1;
        while ($pointer < count($diffs) - 1) {
            if ($diffs[$pointer - 1][0] === self::EQUAL && $diffs[$pointer + 1][0] === self::EQUAL) {
                $prev = $diffs[$pointer - 1][1];
                $cur = $diffs[$pointer][1];
                $nxt = $diffs[$pointer + 1][1];
                $curLength = self::len($cur);
                if (self::sub($cur, $curLength - self::len($prev)) === $prev) {
                    $diffs[$pointer][1] = $prev . self::sub($cur, 0, $curLength - self::len($prev));
                    $diffs[$pointer + 1][1] = $prev . $nxt;
                    array_splice($diffs, $pointer - 1, 1);
                    $changes = true;
                } elseif (self::head($cur, self::len($nxt)) === $nxt) {
                    $diffs[$pointer - 1][1] .= $nxt;
                    $diffs[$pointer][1] = self::tail($cur, self::len($nxt)) . $nxt;
                    array_splice($diffs, $pointer + 1, 1);
                    $changes = true;
                }
            }
            $pointer++;
        }
        if ($changes) {
            self::cleanupMerge($diffs, $fixUnicode);
        }
    }

    /** @return list<array{int, string}>|null */
    private static function makeEditSplice(string $before, string $oldMiddle, string $newMiddle, string $after): ?array
    {
        if (self::isPairStart($before, self::len($before) - 1) || self::isPairEnd($after, 0)) {
            return null;
        }
        $out = [];
        foreach ([[self::EQUAL, $before], [self::DELETE, $oldMiddle], [self::INSERT, $newMiddle], [self::EQUAL, $after]] as $d) {
            if ($d[1] !== '') {
                $out[] = $d;
            }
        }
        return $out;
    }

    private static function rangeOf(mixed $value, string $name, string $snake): mixed
    {
        if (!Js::isObject($value)) {
            return null;
        }
        foreach ([$name, $snake] as $key) {
            $found = Js::get($value, $key);
            if (!($found instanceof Undefined)) {
                return $found;
            }
        }
        return null;
    }

    private static function field(mixed $range, string $name): mixed
    {
        $value = Js::get($range, $name);
        if ($value instanceof Undefined) {
            throw new \TypeError("Cannot read properties of undefined (reading '$name')");
        }
        return $value;
    }

    /** @return list<array{int, string}>|null */
    private static function findCursorEditDiff(string $oldText, string $newText, mixed $cursorPos): ?array
    {
        if (is_int($cursorPos) || is_float($cursorPos)) {
            $oldRange = ['index' => (int) $cursorPos, 'length' => 0];
            $newRange = null;
        } else {
            $oldRange = self::rangeOf($cursorPos, 'oldRange', 'old_range');
            $newRange = self::rangeOf($cursorPos, 'newRange', 'new_range');
        }
        $oldLength = self::len($oldText);
        $newLength = self::len($newText);
        $oldRangeLength = self::field($oldRange, 'length');
        if ($oldRangeLength == 0 && ($newRange === null || self::field($newRange, 'length') == 0)) {
            $oldCursor = (int) self::field($oldRange, 'index');
            $oldBefore = self::slice($oldText, 0, $oldCursor);
            $oldAfter = self::slice($oldText, $oldCursor);
            $maybeNewCursor = $newRange === null ? null : (int) self::field($newRange, 'index');

            // Is this an insert or delete right before oldCursor?
            $newCursor = $oldCursor + $newLength - $oldLength;
            if (($maybeNewCursor === null || $maybeNewCursor === $newCursor) && $newCursor >= 0 && $newCursor <= $newLength) {
                $newBefore = self::head($newText, $newCursor);
                $newAfter = self::tail($newText, $newCursor);
                if ($newAfter === $oldAfter) {
                    $prefixLength = min($oldCursor, $newCursor);
                    $oldPrefix = self::slice($oldBefore, 0, $prefixLength);
                    $newPrefix = self::slice($newBefore, 0, $prefixLength);
                    if ($oldPrefix === $newPrefix) {
                        $oldMiddle = self::slice($oldBefore, $prefixLength);
                        $newMiddle = self::slice($newBefore, $prefixLength);
                        return self::makeEditSplice($oldPrefix, $oldMiddle, $newMiddle, $oldAfter);
                    }
                }
            }

            // Is this an insert or delete right after oldCursor?
            if ($maybeNewCursor === null || $maybeNewCursor === $oldCursor) {
                $cursor = $oldCursor;
                $newBefore = self::slice($newText, 0, $cursor);
                $newAfter = self::slice($newText, $cursor);
                if ($newBefore === $oldBefore) {
                    $suffixLength = min($oldLength - $cursor, $newLength - $cursor);
                    $oldSuffix = self::slice($oldAfter, self::len($oldAfter) - $suffixLength);
                    $newSuffix = self::slice($newAfter, self::len($newAfter) - $suffixLength);
                    if ($oldSuffix === $newSuffix) {
                        $oldMiddle = self::slice($oldAfter, 0, self::len($oldAfter) - $suffixLength);
                        $newMiddle = self::slice($newAfter, 0, self::len($newAfter) - $suffixLength);
                        return self::makeEditSplice($oldBefore, $oldMiddle, $newMiddle, $oldSuffix);
                    }
                }
            }
        }

        if ($oldRangeLength > 0 && $newRange !== null && self::field($newRange, 'length') == 0) {
            $oldIndex = (int) self::field($oldRange, 'index');
            $oldPrefix = self::slice($oldText, 0, $oldIndex);
            $oldSuffix = self::slice($oldText, $oldIndex + (int) $oldRangeLength);
            $prefixLength = self::len($oldPrefix);
            $suffixLength = self::len($oldSuffix);
            if ($newLength >= $prefixLength + $suffixLength) {
                $newPrefix = self::head($newText, $prefixLength);
                $newSuffix = self::slice($newText, $newLength - $suffixLength);
                if ($oldPrefix === $newPrefix && $oldSuffix === $newSuffix) {
                    $oldMiddle = self::slice($oldText, $prefixLength, $oldLength - $suffixLength);
                    $newMiddle = self::slice($newText, $prefixLength, $newLength - $suffixLength);
                    return self::makeEditSplice($oldPrefix, $oldMiddle, $newMiddle, $oldSuffix);
                }
            }
        }

        return null;
    }
}
