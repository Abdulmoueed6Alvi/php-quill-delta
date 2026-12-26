<?php

declare(strict_types=1);

namespace QuillDelta;

/**
 * Formatting attributes on ops, such as ['bold' => true, 'link' => 'https://...']:
 * the AttributeMap functions of quill-delta.
 *
 * compose(), diff(), invert() and transform() treat null as "no attributes",
 * return plain PHP arrays, and return null when nothing is left (invert()
 * returns []). The *Js variants keep JavaScript's
 * difference between a missing value (Undefined) and null; Delta uses those.
 */
final class AttributeMap
{
    /**
     * The attributes of applying $b on top of $a. A key set to null in $b
     * removes it, unless $keepNull is true (then the null stays, as it does
     * for a retain).
     */
    public static function compose(mixed $a = null, mixed $b = null, bool $keepNull = false): ?array
    {
        return self::plain(self::composeJs(self::asJs($a), self::asJs($b), $keepNull));
    }

    /** The attributes that turn $a into $b (null for keys to remove), or null if they are equal. */
    public static function diff(mixed $a = null, mixed $b = null): ?array
    {
        return self::plain(self::diffJs(self::asJs($a), self::asJs($b)));
    }

    /** The attributes that undo applying $attr to $base. */
    public static function invert(mixed $attr = null, mixed $base = null): array
    {
        return self::plain(self::invertJs(self::asJs($attr), self::asJs($base))) ?? [];
    }

    /** $b changed to apply after $a. With $priority, $a wins where both set a key. */
    public static function transform(mixed $a, mixed $b, bool $priority = false): ?array
    {
        return self::plain(self::transformJs(self::asJs($a), self::asJs($b), $priority));
    }

    /** A result as a plain PHP array (null for undefined). */
    private static function plain(mixed $r): ?array
    {
        if ($r === null || $r instanceof Undefined) {
            return null;
        }
        if ($r instanceof \stdClass) {
            return get_object_vars($r);
        }
        return is_array($r) ? $r : null;
    }

    public static function composeJs(mixed $a = null, mixed $b = null, bool $keepNull = false): mixed
    {
        if ($a instanceof Undefined || !self::obj($a)) {
            $a = [];
        }
        if ($b instanceof Undefined || !self::obj($b)) {
            $b = [];
        }
        $attributes = Js::clone($b);
        $wasList = Js::isList($attributes);
        if (!$keepNull) {
            $source = $attributes;
            $attributes = [];
            foreach (self::keysOf($source) as $k) {
                $value = self::get($source, $k);
                if ($value !== null) {
                    $attributes[$k] = $value;
                }
            }
            $wasList = false;
            if ($attributes === []) {
                $attributes = new \stdClass();
            }
        }
        $setKey = false;
        if (Js::isObject($a)) {
            foreach (Js::keys($a) as $key) {
                $value = Js::get($a, $key);
                if ($value instanceof Undefined || !(self::get($b, $key) instanceof Undefined)) {
                    continue;
                }
                if ($attributes === null) {
                    throw new \TypeError("Cannot set properties of null (setting '$key')");
                }
                Js::set($attributes, $key, $value);
                $setKey = true;
            }
        }
        if ($wasList && !$setKey) {
            self::keysOf($attributes);
            return $attributes === [] ? Undefined::value() : $attributes;
        }
        if ($attributes === null) {
            self::keysOf($attributes);
        }
        return self::result($attributes);
    }

    public static function diffJs(mixed $a = null, mixed $b = null): array|\stdClass|null
    {
        if ($a instanceof Undefined || !self::obj($a)) {
            $a = [];
        }
        if ($b instanceof Undefined || !self::obj($b)) {
            $b = [];
        }
        $attributes = [];
        foreach ([...self::keysOf($a), ...self::keysOf($b)] as $key) {
            $aValue = self::get($a, $key);
            $bValue = self::get($b, $key);
            if (!Js::deepEqual($aValue, $bValue)) {
                $attributes[$key] = $bValue instanceof Undefined ? null : $bValue;
            }
        }
        $r = self::result($attributes);
        return $r instanceof Undefined ? null : $r;
    }

    public static function invertJs(mixed $attr = null, mixed $base = null): array|\stdClass
    {
        if ($attr instanceof Undefined || !Js::truthy($attr)) {
            $attr = [];
        }
        if ($base instanceof Undefined) {
            $base = [];
        }
        $memo = [];
        foreach (self::keysOf($base) as $key) {
            $baseValue = self::get($base, $key);
            $attrValue = self::get($attr, $key);
            if (!Js::strictEqual($baseValue, $attrValue) && !($attrValue instanceof Undefined)) {
                $memo[$key] = $baseValue;
            }
        }
        foreach (self::keysOf($attr) as $key) {
            $attrValue = self::get($attr, $key);
            $baseValue = self::get($base, $key);
            if (!Js::strictEqual($attrValue, $baseValue) && $baseValue instanceof Undefined) {
                $memo[$key] = null;
            }
        }
        return Js::order($memo);
    }

    public static function transformJs(mixed $a, mixed $b, bool $priority = false): mixed
    {
        if (!self::obj($a)) {
            return $b;
        }
        if (!self::obj($b)) {
            return Undefined::value();
        }
        if (!$priority) {
            return $b;
        }
        $attributes = [];
        foreach (self::keysOf($b) as $key) {
            if (self::get($a, $key) instanceof Undefined) {
                $attributes[$key] = self::get($b, $key);
            }
        }
        return self::result($attributes);
    }

    private static function asJs(mixed $value): mixed
    {
        return $value === null ? Undefined::value() : $value;
    }

    /** typeof value === "object" (true for null too) */
    private static function obj(mixed $value): bool
    {
        return $value === null || Js::isObject($value);
    }

    /** @return list<string> */
    private static function keysOf(mixed $value): array
    {
        if ($value === null || $value instanceof Undefined) {
            throw new \TypeError('Cannot convert undefined or null to object');
        }
        if (Js::isObject($value)) {
            return Js::keys($value);
        }
        if (is_string($value)) {
            $n = Js::u16len($value);
            return $n === 0 ? [] : array_map('strval', range(0, $n - 1));
        }
        return [];
    }

    private static function get(mixed $obj, string $key): mixed
    {
        if (Js::isObject($obj) || $obj === null || $obj instanceof Undefined || is_string($obj)) {
            return Js::get($obj, $key);
        }
        return Undefined::value();
    }

    private static function result(array|\stdClass $attributes): mixed
    {
        $vars = is_array($attributes) ? $attributes : get_object_vars($attributes);
        return $vars === [] ? Undefined::value() : Js::order($vars);
    }
}
