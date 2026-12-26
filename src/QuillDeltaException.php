<?php

declare(strict_types=1);

namespace QuillDelta;

/**
 * Thrown where quill-delta throws an Error: diff() on a non-document, an
 * embed type with no registered handler, embed types that do not match, and
 * so on.
 */
class QuillDeltaException extends \RuntimeException
{
}
