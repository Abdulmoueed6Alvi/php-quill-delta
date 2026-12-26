<?php

declare(strict_types=1);

namespace QuillDelta;

/**
 * JavaScript's undefined: a property that is not there, as opposed to null.
 *
 * AttributeMap's *Js functions take and return it where quill-delta tells
 * undefined and null apart. Get the one instance with Undefined::value().
 */
final class Undefined
{
    private static ?Undefined $instance = null;

    private function __construct()
    {
    }

    public static function value(): self
    {
        return self::$instance ??= new self();
    }

    public function __toString(): string
    {
        return 'undefined';
    }
}
