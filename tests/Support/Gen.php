<?php

declare(strict_types=1);

namespace QuillDelta\Tests\Support;

use QuillDelta\Delta;
use QuillDelta\Js;
use QuillDelta\Json;
use QuillDelta\QuillDeltaException;

/**
 * Random documents and changes for the compatibility tests. The same seed
 * gives the same calls on every run.
 */
final class Gen
{
    private const WORDS = ['a', 'b', 'ab', 'the', 'cat', ' ', '  ', "\n", "\n\n", 'é', '😀', 'x😀y', '中文',
        'hello world', "\t", '.', 'Ab'];
    private const ATTR_KEYS = ['bold', 'italic', 'color', 'link', 'header', 'align', 'list'];

    private int $state;

    public function __construct(int $seed)
    {
        $this->state = ($seed * 2654435761 + 1) & 0x7FFFFFFF;
    }

    /** A float in [0, 1) from a small linear congruential generator (no global state). */
    private function rand(): float
    {
        $this->state = ($this->state * 1103515245 + 12345) & 0x7FFFFFFF;
        return $this->state / 2147483648.0;
    }

    private function randInt(int $low, int $high): int
    {
        return $low + (int) floor($this->rand() * ($high - $low + 1));
    }

    /**
     * @template T
     * @param list<T> $list
     * @return T
     */
    private function choice(array $list): mixed
    {
        return $list[(int) floor($this->rand() * count($list))];
    }

    private function text(int $maxWords = 6): string
    {
        $out = '';
        $n = $this->randInt(1, $maxWords);
        for ($i = 0; $i < $n; $i++) {
            $out .= $this->choice(self::WORDS);
        }
        return $out;
    }

    private function value(bool $allowNull): mixed
    {
        $x = $this->rand();
        return match (true) {
            $allowNull && $x < 0.2 => null,
            $x < 0.45 => true,
            $x < 0.65 => $this->choice(['red', 'blue', 'https://a.example', '']),
            $x < 0.8 => $this->choice([1, 2, 3, 0]),
            $x < 0.9 => false,
            default => ['v' => $this->choice([1, 2])],
        };
    }

    /** @return array<string, mixed>|null */
    private function attrs(bool $allowNull = false, float $prob = 0.4): ?array
    {
        if ($this->rand() > $prob) {
            return null;
        }
        $keys = self::ATTR_KEYS;
        $n = $this->randInt(1, 3);
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $k = (int) floor($this->rand() * count($keys));
            $key = $keys[$k];
            array_splice($keys, $k, 1);
            $out[$key] = $this->value($allowNull);
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private function embed(int $depth = 0): array
    {
        if ($depth < 1 && $this->rand() < 0.4) {
            return ['delta' => $this->document($depth + 1, 3)->ops];
        }
        return ['image' => $this->choice(['a.png', 'b.png'])];
    }

    private function document(int $depth = 0, int $maxOps = 6): Delta
    {
        $d = new Delta();
        $n = $this->randInt(0, $maxOps);
        for ($i = 0; $i < $n; $i++) {
            if ($this->rand() < 0.12) {
                $d->insert($this->embed($depth), $this->attrs());
            } else {
                $d->insert($this->text(), $this->attrs());
            }
        }
        if ($this->rand() < 0.8) {
            $d->insert("\n", $this->attrs());
        }
        return $d;
    }

    /** A change that fits $doc (mostly), built from the doc's own ops. */
    private function change(Delta $doc, int $depth = 0): Delta
    {
        $ops = [];
        foreach ($doc->ops as $op) {
            $length = (int) (new Delta([$op]))->length();
            $pos = 0;
            while ($pos < $length) {
                $n = $this->randInt(1, max(1, $length - $pos));
                $kind = $this->rand();
                if ($kind < 0.18) {
                    $ops[] = $this->insertOp();
                    continue;
                }
                if ($kind < 0.45) {
                    $ops[] = ['delete' => $n];
                } elseif ($kind < 0.65 && is_array($op['insert'] ?? null) && isset($op['insert']['delta']) && $depth < 1) {
                    $inner = new Delta($op['insert']['delta']);
                    $retain = ['retain' => ['delta' => $this->change($inner, $depth + 1)->ops]];
                    $a = $this->attrs(true);
                    if ($a !== null) {
                        $retain['attributes'] = $a;
                    }
                    $ops[] = $retain;
                    $n = 1;
                } elseif ($kind >= 0.65 && $kind < 0.655) {
                    // sometimes wrong on purpose: an embed retain on text
                    $ops[] = ['retain' => ['delta' => [['insert' => 'z']]]];
                    $n = 1;
                } else {
                    $retain = ['retain' => $n];
                    $a = $this->attrs(true);
                    if ($a !== null) {
                        $retain['attributes'] = $a;
                    }
                    $ops[] = $retain;
                }
                $pos += $n;
            }
        }
        if ($this->rand() < 0.3) {
            $ops[] = $this->insertOp();
        }
        if ($this->rand() < 0.1) {
            $ops[] = ['retain' => $this->randInt(1, 5)];
        }
        $d = new Delta();
        foreach ($ops as $op) {
            $d->push($op);
        }
        return $d;
    }

    private function apply(Delta $doc, Delta $change): Delta
    {
        try {
            return $doc->compose($change);
        } catch (QuillDeltaException) {
            return $doc;
        }
    }

    /** @return array<string, mixed> */
    private function insertOp(): array
    {
        $op = ['insert' => $this->rand() < 0.1 ? $this->embed() : $this->text(3)];
        $a = $this->attrs();
        if ($a !== null) {
            $op['attributes'] = $a;
        }
        return $op;
    }

    private function cursor(string $a): mixed
    {
        $x = $this->rand();
        $n = Js::u16len($a);
        if ($x < 0.5) {
            return null;
        }
        if ($x < 0.75) {
            return $this->randInt(-1, $n + 1);
        }
        $oldLength = $this->choice([0, 0, 1, 2]);
        return [
            'oldRange' => ['index' => $this->randInt(0, $n), 'length' => $oldLength],
            'newRange' => ['index' => $this->randInt(0, $n + 2), 'length' => $this->choice([0, 0, 1])],
        ];
    }

    private function plain(Delta $doc): string
    {
        $out = '';
        foreach ($doc->ops as $op) {
            $out .= is_string($op['insert'] ?? null) ? $op['insert'] : "\0";
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $call
     * @return array<string, mixed>
     */
    private function withCursor(array $call, string $text): array
    {
        $c = $this->cursor($text);
        if ($c !== null) {
            $call['cursor'] = $c;
        }
        return $call;
    }

    /**
     * $count rounds of random calls, as JSON lines.
     *
     * @return list<string>
     */
    public function calls(int $count): array
    {
        $out = [];
        for ($round = 0; $round < $count; $round++) {
            // Now and then a longer document, so the text diff takes its slower paths.
            $doc = $this->rand() < 0.15 ? $this->document(0, 30) : $this->document();
            $x = $this->rand();
            if ($x < 0.2) {
                $out[] = ['op' => 'compose', 'a' => $doc->ops, 'b' => $this->change($doc)->ops];
                $c1 = $this->change($doc);
                $out[] = ['op' => 'compose', 'a' => $c1->ops, 'b' => $this->change($this->apply($doc, $c1))->ops];
            } elseif ($x < 0.38) {
                $a = $this->change($doc);
                $b = $this->change($doc);
                $out[] = ['op' => 'transform', 'a' => $a->ops, 'b' => $b->ops, 'priority' => $this->rand() < 0.5];
                $out[] = ['op' => 'transformPosition', 'a' => $a->ops, 'index' => $this->randInt(0, (int) $doc->length() + 2),
                    'priority' => $this->rand() < 0.5];
            } elseif ($x < 0.56) {
                $other = $this->rand() < 0.3 ? $this->document() : $this->apply($doc, $this->change($doc));
                foreach ($other->ops as $op) {
                    if (!is_string($op['insert'] ?? null) && !is_array($op['insert'] ?? null)) {
                        $other = $this->document();
                        break;
                    }
                }
                $out[] = $this->withCursor(['op' => 'diff', 'a' => $doc->ops, 'b' => $other->ops], $this->plain($doc));
            } elseif ($x < 0.7) {
                $out[] = ['op' => 'roundtrip', 'a' => $doc->ops, 'b' => $this->change($doc)->ops];
                $out[] = ['op' => 'invert', 'a' => $this->change($doc)->ops, 'b' => $doc->ops];
            } elseif ($x < 0.76) {
                $n = (int) $doc->length();
                $call = ['op' => 'slice', 'a' => $doc->ops, 'start' => $this->randInt(0, $n + 1)];
                if ($this->rand() < 0.7) {
                    $call['end'] = $this->randInt(0, $n + 2);
                }
                $out[] = $call;
                $out[] = ['op' => 'concat', 'a' => $this->change($doc)->ops, 'b' => $this->change($doc)->ops];
            } elseif ($x < 0.82) {
                $call = ['op' => 'eachLine', 'a' => $doc->ops];
                if ($this->rand() < 0.3) {
                    $call['stop'] = $this->randInt(0, 3);
                }
                if ($this->rand() < 0.2) {
                    $call['newline'] = $this->choice(['a', ' ', "\n\n", '😀']);
                }
                $out[] = $call;
                $out[] = ['op' => 'length', 'a' => $this->change($doc)->ops];
                $out[] = ['op' => 'chop', 'a' => $this->change($doc)->ops];
            } elseif ($x < 0.88) {
                $calls = [];
                $n = $this->randInt(1, 8);
                for ($i = 0; $i < $n; $i++) {
                    $m = $this->rand();
                    if ($m < 0.4) {
                        $a = $this->attrs(true);
                        $calls[] = $a === null ? ['insert', $this->text(2)] : ['insert', $this->text(2), $a];
                    } elseif ($m < 0.5) {
                        $calls[] = ['insert', $this->embed()];
                    } elseif ($m < 0.75) {
                        $a = $this->attrs(true);
                        $len = $this->randInt(-1, 4);
                        $calls[] = $a === null ? ['retain', $len] : ['retain', $len, $a];
                    } elseif ($m < 0.8) {
                        $calls[] = ['retain', ['delta' => [['insert' => 'q']]]];
                    } else {
                        $calls[] = ['delete', $this->randInt(-1, 4)];
                    }
                }
                $out[] = ['op' => 'build', 'calls' => $calls];
            } elseif ($x < 0.94) {
                $fn = $this->choice(['compose', 'diff', 'invert', 'transform']);
                $args = [$this->attrArg(), $this->attrArg()];
                if ($fn === 'invert') {
                    // (JavaScript would read String.prototype methods such as "link" off a string)
                    $args = array_map(static fn (mixed $v): mixed => $v === 'str' ? new \stdClass() : $v, $args);
                }
                if ($fn === 'compose' || $fn === 'transform') {
                    $args[] = $this->rand() < 0.5;
                }
                $out[] = ['op' => 'attr', 'fn' => $fn, 'args' => $args];
            } else {
                $size = $this->rand() < 0.3 ? 40 : 8;
                $ta = $this->text($size);
                $tb = $this->text($size);
                if ($this->rand() < 0.5) {
                    $edits = $this->randInt(1, 4);
                    for ($e = 0; $e < $edits; $e++) {
                        $len = mb_strlen($tb, 'UTF-8');
                        $i = $this->randInt(0, $len);
                        $j = $this->randInt(0, $len);
                        if ($i > $j) {
                            [$i, $j] = [$j, $i];
                        }
                        $tb = mb_substr($tb, 0, $i, 'UTF-8') . $this->text(2) . mb_substr($tb, $j, null, 'UTF-8');
                    }
                    if ($this->rand() < 0.3) {
                        $third = intdiv(mb_strlen($ta, 'UTF-8'), 3);
                        $tb = mb_substr($ta, 0, $third, 'UTF-8') . $tb . mb_substr($ta, $third, null, 'UTF-8');
                    }
                }
                $out[] = $this->withCursor(['op' => 'fastDiff', 'a' => $ta, 'b' => $tb, 'cleanup' => $this->rand() < 0.6], $ta);
            }
        }
        return array_map([Json::class, 'encode'], $out);
    }

    private function attrArg(): mixed
    {
        $x = $this->rand();
        if ($x < 0.08) {
            return null;
        }
        if ($x < 0.15) {
            return '__undefined__';
        }
        if ($x < 0.2) {
            return 'str';
        }
        return $this->attrs(true, 1.0) ?? new \stdClass();
    }
}
