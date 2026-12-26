<?php

declare(strict_types=1);

namespace QuillDelta;

/**
 * Helpers that give PHP values JavaScript's semantics, so results match
 * quill-delta exactly.
 *
 * Values follow JSON's shapes: a JavaScript array is a PHP list, a JavaScript
 * object is an associative array or a \stdClass (Json::decode() makes a
 * \stdClass only for objects that PHP would otherwise mistake for a list,
 * such as {} or {"0": "a"}).
 *
 * Strings are measured and cut in UTF-16 code units, as in JavaScript.
 * A lone UTF-16 surrogate (half an emoji, which JavaScript allows) is kept as
 * its three WTF-8 bytes; Json::encode() writes it back as \udxxx.
 *
 * A string "in units" is the UTF-16BE encoding of the text: two bytes per
 * code unit.
 *
 * @internal
 */
final class Js
{
    private const INDEX_KEY = '/\A(?:0|[1-9][0-9]*)\z/';

    // --- strings in UTF-16 code units --------------------------------------------

    public static function isAscii(string $s): bool
    {
        return preg_match('/[\x80-\xFF]/', $s) !== 1;
    }

    /** The string in units (UTF-16BE). */
    public static function toUnits(string $s): string
    {
        if ($s === '') {
            return '';
        }
        if (self::isAscii($s) || mb_check_encoding($s, 'UTF-8')) {
            return mb_convert_encoding($s, 'UTF-16BE', 'UTF-8');
        }
        $out = '';
        foreach (self::codePoints($s) as $cp) {
            if ($cp > 0xFFFF) {
                $cp -= 0x10000;
                $out .= pack('nn', 0xD800 | ($cp >> 10), 0xDC00 | ($cp & 0x3FF));
            } else {
                $out .= pack('n', $cp);
            }
        }
        return $out;
    }

    /** A string in units back to UTF-8, joining surrogate pairs (lone ones stay, as WTF-8). */
    public static function fromUnits(string $units): string
    {
        if ($units === '') {
            return '';
        }
        if (preg_match('/[\xD8-\xDF]/', $units) !== 1) {
            return mb_convert_encoding($units, 'UTF-8', 'UTF-16BE');
        }
        $codes = array_values(unpack('n*', $units));
        $n = count($codes);
        $lone = false;
        for ($i = 0; $i < $n; $i++) {
            $u = $codes[$i];
            if ($u >= 0xD800 && $u <= 0xDBFF && $i + 1 < $n && $codes[$i + 1] >= 0xDC00 && $codes[$i + 1] <= 0xDFFF) {
                $i++;
            } elseif ($u >= 0xD800 && $u <= 0xDFFF) {
                $lone = true;
                break;
            }
        }
        if (!$lone) {
            return mb_convert_encoding($units, 'UTF-8', 'UTF-16BE');
        }
        return self::fromCodeUnits($codes);
    }

    /** @param list<int> $codes UTF-16 code units */
    public static function fromCodeUnits(array $codes): string
    {
        $out = '';
        $n = count($codes);
        for ($i = 0; $i < $n; $i++) {
            $u = $codes[$i];
            if ($u >= 0xD800 && $u <= 0xDBFF && $i + 1 < $n && $codes[$i + 1] >= 0xDC00 && $codes[$i + 1] <= 0xDFFF) {
                $out .= self::utf8(0x10000 + (($u - 0xD800) << 10) + ($codes[$i + 1] - 0xDC00));
                $i++;
            } else {
                $out .= self::utf8($u);
            }
        }
        return $out;
    }

    /** A code point as UTF-8 bytes (surrogates too, giving WTF-8). */
    public static function utf8(int $cp): string
    {
        if ($cp < 0x80) {
            return chr($cp);
        }
        if ($cp < 0x800) {
            return chr(0xC0 | ($cp >> 6)) . chr(0x80 | ($cp & 0x3F));
        }
        if ($cp < 0x10000) {
            return chr(0xE0 | ($cp >> 12)) . chr(0x80 | (($cp >> 6) & 0x3F)) . chr(0x80 | ($cp & 0x3F));
        }
        return chr(0xF0 | ($cp >> 18)) . chr(0x80 | (($cp >> 12) & 0x3F)) . chr(0x80 | (($cp >> 6) & 0x3F))
            . chr(0x80 | ($cp & 0x3F));
    }

    /**
     * The code points of a UTF-8 or WTF-8 string. A byte that starts no
     * valid sequence counts as U+FFFD.
     *
     * @return list<int>
     */
    public static function codePoints(string $s): array
    {
        $out = [];
        $n = strlen($s);
        $i = 0;
        while ($i < $n) {
            $b = ord($s[$i]);
            if ($b < 0x80) {
                $out[] = $b;
                $i++;
                continue;
            }
            if ($b >= 0xC2 && $b <= 0xDF) {
                $len = 2;
                $cp = $b & 0x1F;
                $min = 0x80;
            } elseif ($b >= 0xE0 && $b <= 0xEF) {
                $len = 3;
                $cp = $b & 0x0F;
                $min = 0x800;
            } elseif ($b >= 0xF0 && $b <= 0xF4) {
                $len = 4;
                $cp = $b & 0x07;
                $min = 0x10000;
            } else {
                $out[] = 0xFFFD;
                $i++;
                continue;
            }
            if ($i + $len > $n) {
                $out[] = 0xFFFD;
                $i++;
                continue;
            }
            $ok = true;
            for ($k = 1; $k < $len; $k++) {
                $c = ord($s[$i + $k]);
                if (($c & 0xC0) !== 0x80) {
                    $ok = false;
                    break;
                }
                $cp = ($cp << 6) | ($c & 0x3F);
            }
            if (!$ok || $cp < $min || $cp > 0x10FFFF) {
                $out[] = 0xFFFD;
                $i++;
                continue;
            }
            $out[] = $cp;
            $i += $len;
        }
        return $out;
    }

    /** The string's length in UTF-16 code units, as JavaScript's length. */
    public static function u16len(string $s): int
    {
        if (self::isAscii($s)) {
            return strlen($s);
        }
        if (mb_check_encoding($s, 'UTF-8')) {
            return mb_strlen($s, 'UTF-8') + preg_match_all('/[\xF0-\xF4]/', $s);
        }
        return intdiv(strlen(self::toUnits($s)), 2);
    }

    /** $s.slice(start, end) with JavaScript's UTF-16 indexes (start >= 0). */
    public static function u16slice(string $s, int $start, ?int $end = null): string
    {
        if (self::isAscii($s)) {
            $n = strlen($s);
            $end = $end === null || $end > $n ? $n : $end;
            return $start >= $end ? '' : substr($s, $start, $end - $start);
        }
        $u = self::toUnits($s);
        $n = intdiv(strlen($u), 2);
        $end = $end === null || $end > $n ? $n : $end;
        if ($start >= $end) {
            return '';
        }
        return self::fromUnits(substr($u, 2 * $start, 2 * ($end - $start)));
    }

    /** indexOf on strings in units: the first code unit index of $pattern at or after $from, or -1. */
    public static function unitIndexOf(string $units, string $pattern, int $from = 0): int
    {
        if (2 * $from > strlen($units)) {
            return -1;
        }
        $from = max(0, $from);
        if ($pattern === '') {
            return $from;
        }
        $pos = 2 * $from;
        while (($found = strpos($units, $pattern, $pos)) !== false) {
            if (($found & 1) === 0) {
                return $found >> 1;
            }
            $pos = $found + 1;
        }
        return -1;
    }

    /** $a + $b, joining a high surrogate at the end of $a with a low one at the start of $b. */
    public static function concat(string $a, string $b): string
    {
        if ($a !== '' && $b !== '' && self::endsWithHigh($a) && self::startsWithLow($b)) {
            return self::fromUnits(self::toUnits($a) . self::toUnits($b));
        }
        return $a . $b;
    }

    private static function endsWithHigh(string $s): bool
    {
        $n = strlen($s);
        return $n >= 3 && ord($s[$n - 3]) === 0xED && ord($s[$n - 2]) >= 0xA0 && ord($s[$n - 2]) <= 0xAF;
    }

    private static function startsWithLow(string $s): bool
    {
        return strlen($s) >= 3 && ord($s[0]) === 0xED && ord($s[1]) >= 0xB0 && ord($s[1]) <= 0xBF;
    }

    // --- values ------------------------------------------------------------------

    /** typeof x === "number" */
    public static function isNumber(mixed $x): bool
    {
        return is_int($x) || is_float($x);
    }

    /** typeof x === "object" && x !== null */
    public static function isObject(mixed $x): bool
    {
        return is_array($x) || $x instanceof \stdClass;
    }

    /** A JavaScript plain object: a \stdClass or an array that is not a list. */
    public static function isHash(mixed $x): bool
    {
        return $x instanceof \stdClass || (is_array($x) && !array_is_list($x));
    }

    /** A JavaScript array: a PHP list (including []). */
    public static function isList(mixed $x): bool
    {
        return is_array($x) && array_is_list($x);
    }

    public static function typeof(mixed $x): string
    {
        return match (true) {
            $x instanceof Undefined => 'undefined',
            $x === null, is_array($x), is_object($x) && !($x instanceof \Closure) => 'object',
            is_bool($x) => 'boolean',
            is_int($x), is_float($x) => 'number',
            is_string($x) => 'string',
            $x instanceof \Closure => 'function',
            default => 'object',
        };
    }

    /** JavaScript truthiness: empty objects and arrays are true; 0, NaN and "" are false. */
    public static function truthy(mixed $x): bool
    {
        return match (true) {
            $x === null, $x === false, $x instanceof Undefined => false,
            is_float($x) => !(is_nan($x) || $x == 0.0),
            is_int($x) => $x !== 0,
            is_string($x) => $x !== '',
            default => true,
        };
    }

    /** a === b: objects by identity, numbers by value, no type coercion. */
    public static function strictEqual(mixed $a, mixed $b): bool
    {
        if (self::isObject($a) || self::isObject($b)) {
            return is_object($a) && $a === $b;
        }
        if (self::isNumber($a) && self::isNumber($b)) {
            return $a == $b;
        }
        return $a === $b;
    }

    /** lodash's isEqual for JSON-like values (deep; key order does not matter). */
    public static function deepEqual(mixed $a, mixed $b): bool
    {
        if (self::isHash($a)) {
            if (!self::isHash($b)) {
                return false;
            }
            $va = is_array($a) ? $a : get_object_vars($a);
            $vb = is_array($b) ? $b : get_object_vars($b);
            if (count($va) !== count($vb)) {
                return false;
            }
            foreach ($va as $k => $v) {
                if (!array_key_exists($k, $vb) || !self::deepEqual($v, $vb[$k])) {
                    return false;
                }
            }
            return true;
        }
        if (is_array($a)) {
            if (!self::isList($b) || count($a) !== count($b)) {
                return false;
            }
            foreach ($a as $i => $v) {
                if (!self::deepEqual($v, $b[$i])) {
                    return false;
                }
            }
            return true;
        }
        if (self::isObject($b)) {
            return false;
        }
        if (is_float($a) && is_float($b) && is_nan($a) && is_nan($b)) {
            return true;
        }
        if (self::isNumber($a) && self::isNumber($b)) {
            return $a == $b;
        }
        return $a === $b;
    }

    /** lodash's cloneDeep for JSON-like values (PHP arrays copy themselves; \stdClass does not). */
    public static function clone(mixed $x): mixed
    {
        if (is_array($x)) {
            foreach ($x as $k => $v) {
                if (is_array($v) || $v instanceof \stdClass) {
                    $x[$k] = self::clone($v);
                }
            }
            return $x;
        }
        if ($x instanceof \stdClass) {
            $out = new \stdClass();
            foreach (get_object_vars($x) as $k => $v) {
                $out->{$k} = self::clone($v);
            }
            return $out;
        }
        return $x;
    }

    // --- object keys -------------------------------------------------------------

    public static function isIndexKey(string $key): bool
    {
        return preg_match(self::INDEX_KEY, $key) === 1 && (strlen($key) < 10 || (int) $key < 4294967295);
    }

    /**
     * Object.keys(x) for an object or array: integer-like keys first in
     * numeric order, then the rest in insertion order.
     *
     * @param array<mixed>|\stdClass $x
     * @return list<string>
     */
    public static function keys(array|\stdClass $x): array
    {
        if (is_array($x) && array_is_list($x)) {
            return array_map('strval', array_keys($x));
        }
        $ks = array_map('strval', array_keys(is_array($x) ? $x : get_object_vars($x)));
        $ints = [];
        $rest = [];
        foreach ($ks as $k) {
            if (self::isIndexKey($k)) {
                $ints[] = $k;
            } else {
                $rest[] = $k;
            }
        }
        if ($ints === []) {
            return $ks;
        }
        usort($ints, static fn (string $p, string $q): int => (int) $p <=> (int) $q);
        return array_merge($ints, $rest);
    }

    /** obj[key] for an object, an array or a string; Undefined when it is not there. */
    public static function get(mixed $obj, string $key): mixed
    {
        if (is_array($obj)) {
            if (array_is_list($obj) && !self::isIndexKey($key)) {
                return Undefined::value();
            }
            return array_key_exists($key, $obj) ? $obj[$key] : Undefined::value();
        }
        if ($obj instanceof \stdClass) {
            return property_exists($obj, $key) ? $obj->{$key} : Undefined::value();
        }
        if ($obj === null) {
            throw new \TypeError("Cannot read properties of null (reading '$key')");
        }
        if ($obj instanceof Undefined) {
            throw new \TypeError("Cannot read properties of undefined (reading '$key')");
        }
        if (is_string($obj) && self::isIndexKey($key) && (int) $key < self::u16len($obj)) {
            return self::u16slice($obj, (int) $key, (int) $key + 1);
        }
        return Undefined::value();
    }

    /** obj[key] = value for an object or array (an array becomes an object if needed). */
    public static function set(array|\stdClass &$obj, string $key, mixed $value): void
    {
        if (is_array($obj)) {
            $obj[$key] = $value;
        } else {
            $obj->{$key} = $value;
        }
    }

    /**
     * The object with its keys in JavaScript's order. An object that PHP
     * would take for a list (no keys, or keys 0, 1, 2...) comes back as a
     * \stdClass so it stays an object.
     *
     * @param array<mixed>|\stdClass $obj
     * @return array<string, mixed>|\stdClass
     */
    public static function order(array|\stdClass $obj): array|\stdClass
    {
        $vars = is_array($obj) ? $obj : get_object_vars($obj);
        $out = [];
        foreach (self::keys($vars === [] ? new \stdClass() : $vars) as $k) {
            $out[$k] = $vars[$k];
        }
        if (array_is_list($out)) {
            return (object) $out;
        }
        return $out;
    }
}
