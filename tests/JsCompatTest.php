<?php

declare(strict_types=1);

namespace QuillDelta\Tests;

use PHPUnit\Framework\TestCase;
use QuillDelta\Tests\Support\Compat;
use QuillDelta\Tests\Support\Gen;

/**
 * This library against quill-delta 5.1.0 itself, run in Node (tests/js).
 * Skipped without node and `npm install` in tests/js, unless QUILLDELTA_REQUIRE_JS=1.
 *
 * QUILLDELTA_SEEDS picks the random seeds: comma-separated seeds or ranges,
 * such as "1-50" (default 1-3). QUILLDELTA_CALLS sets the rounds per seed (300).
 */
final class JsCompatTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        Compat::registerEmbed();
    }

    protected function setUp(): void
    {
        if (Compat::node() === null) {
            $this->markTestSkipped('needs node and `npm install` in tests/js');
        }
    }

    /** @param list<string> $lines */
    private function check(array $lines): void
    {
        $message = Compat::check($lines);
        if ($message !== null) {
            $this->fail($message);
        }
        $this->assertTrue(true);
    }

    public function testHandpickedCallsMatchQuillDelta(): void
    {
        $text = (string) file_get_contents(__DIR__ . '/fixtures/handpicked.jsonl');
        $this->check(array_values(array_filter(explode("\n", $text), static fn (string $l): bool => $l !== '')));
    }

    public function testRandomCallsMatchQuillDelta(): void
    {
        $calls = (int) (getenv('QUILLDELTA_CALLS') ?: 300);
        foreach (self::seeds() as $seed) {
            $message = Compat::check((new Gen($seed))->calls($calls));
            if ($message !== null) {
                $this->fail("seed $seed: $message");
            }
        }
        $this->assertTrue(true);
    }

    /** @return list<int> */
    private static function seeds(): array
    {
        $seeds = [];
        foreach (explode(',', getenv('QUILLDELTA_SEEDS') ?: '1-3') as $part) {
            $bounds = explode('-', trim($part), 2);
            $first = (int) $bounds[0];
            $last = isset($bounds[1]) ? (int) $bounds[1] : $first;
            for ($s = $first; $s <= $last; $s++) {
                $seeds[] = $s;
            }
        }
        return $seeds;
    }
}
