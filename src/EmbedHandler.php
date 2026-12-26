<?php

declare(strict_types=1);

namespace QuillDelta;

/**
 * How to compose, invert and transform the data of one embed type, so embeds
 * of that type can be retained (changed in place), as Quill does for tables.
 * Register one with Delta::registerEmbed().
 */
interface EmbedHandler
{
    /** The data of applying $b on top of $a. */
    public function compose(mixed $a, mixed $b, bool $keepNull): mixed;

    /** The change that undoes $a, given the data $b it was applied to. */
    public function invert(mixed $a, mixed $b): mixed;

    /** $b changed to apply after $a. */
    public function transform(mixed $a, mixed $b, bool $priority): mixed;
}
