<?php

declare(strict_types=1);

namespace QuillDelta;

/**
 * A rich text document, or a change to one, as a list of ops.
 *
 * Works like quill-delta's Delta: build one with insert(), retain() and
 * delete(), then compose(), transform(), diff() or invert() it. The ops are
 * plain PHP arrays, so a delta goes to and from JSON unchanged, and every
 * result is the same as quill-delta 5.1.0's (lengths count UTF-16 code
 * units, as JavaScript's do).
 *
 * new Delta($ops) takes a list of ops, an array or object with an 'ops' list
 * (such as decoded JSON), or another Delta.
 *
 * @implements \IteratorAggregate<int, array<string, mixed>>
 */
class Delta implements \IteratorAggregate, \Countable, \JsonSerializable
{
    /** @var array<string, EmbedHandler> */
    private static array $handlers = [];

    /** @var list<array<string, mixed>> */
    public array $ops;

    public function __construct(mixed $ops = null)
    {
        $this->ops = $ops === null ? [] : self::opsOf($ops);
    }

    // --- embeds --------------------------------------------------------------------

    /**
     * Registers how to compose, invert and transform embeds of one type, so
     * embeds of that type can be retained (changed), as Quill does for tables.
     */
    public static function registerEmbed(string $embedType, EmbedHandler $handler): void
    {
        self::$handlers[$embedType] = $handler;
    }

    public static function unregisterEmbed(string $embedType): void
    {
        unset(self::$handlers[$embedType]);
    }

    public static function getHandler(string $embedType): EmbedHandler
    {
        $handler = self::$handlers[$embedType] ?? null;
        if ($handler === null) {
            throw new QuillDeltaException("no handlers for embed type \"$embedType\"");
        }
        return $handler;
    }

    // --- JSON ----------------------------------------------------------------------

    /**
     * A Delta from JSON text: {"ops": [...]} or a bare list of ops. Lone UTF-16
     * surrogates ("\ud83d") are kept, as JavaScript keeps them.
     *
     * @throws \JsonException
     */
    public static function fromJson(string $json): self
    {
        return new self(Json::decode($json));
    }

    /** JSON text, exactly as JSON.stringify(delta) writes it in JavaScript. */
    public function toJson(): string
    {
        return Json::encode(['ops' => $this->ops]);
    }

    /** @return array{ops: list<array<string, mixed>>} */
    public function toArray(): array
    {
        return ['ops' => $this->ops];
    }

    /** @return array{ops: list<array<string, mixed>>} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function __toString(): string
    {
        return $this->toJson();
    }

    /** The same ops (deep equality, as lodash's isEqual). */
    public function equals(mixed $other): bool
    {
        return $other instanceof self && Js::deepEqual($this->ops, $other->ops);
    }

    // --- building --------------------------------------------------------------------

    /**
     * Inserts text (a string) or an embed (such as ['image' => $url]).
     *
     * @param array<string, mixed>|\stdClass|null $attributes
     */
    public function insert(mixed $arg, array|\stdClass|null $attributes = null): static
    {
        if ($arg === '') {
            return $this;
        }
        $newOp = ['insert' => $arg];
        if (self::hasKeys($attributes)) {
            $newOp['attributes'] = $attributes;
        }
        return $this->push($newOp);
    }

    /** Deletes $length characters. */
    public function delete(int|float $length): static
    {
        if ($length <= 0) {
            return $this;
        }
        return $this->push(['delete' => $length]);
    }

    /**
     * Keeps $length characters, optionally changing their attributes (null
     * removes one). $length can also be an embed change such as ['table' => $ops].
     *
     * @param array<string, mixed>|\stdClass|null $attributes
     */
    public function retain(mixed $length, array|\stdClass|null $attributes = null): static
    {
        if ((is_int($length) || is_float($length)) && $length <= 0) {
            return $this;
        }
        $newOp = ['retain' => $length];
        if (self::hasKeys($attributes)) {
            $newOp['attributes'] = $attributes;
        }
        return $this->push($newOp);
    }

    /**
     * Adds an op at the end, merging it with the last op where possible.
     *
     * @param array<string, mixed>|\stdClass $newOp
     */
    public function push(array|\stdClass $newOp): static
    {
        $index = count($this->ops);
        $lastOp = $index > 0 ? $this->ops[$index - 1] : null;
        $newOp = Js::clone(is_array($newOp) ? $newOp : get_object_vars($newOp));
        if (is_array($lastOp)) {
            if (Js::isNumber($newOp['delete'] ?? null) && Js::isNumber($lastOp['delete'] ?? null)) {
                $this->ops[$index - 1] = ['delete' => $lastOp['delete'] + $newOp['delete']];
                return $this;
            }
            // It does not matter whether we insert before or after deleting at
            // the same index, so always insert first.
            if (Js::isNumber($lastOp['delete'] ?? null) && !self::missing($newOp['insert'] ?? null)) {
                $index--;
                $lastOp = $index > 0 ? $this->ops[$index - 1] : null;
                if (!is_array($lastOp)) {
                    array_unshift($this->ops, $newOp);
                    return $this;
                }
            }
            if (Js::deepEqual(self::attrs($newOp), self::attrs($lastOp))) {
                $newInsert = $newOp['insert'] ?? null;
                $lastInsert = $lastOp['insert'] ?? null;
                if (is_string($newInsert) && is_string($lastInsert)) {
                    $merged = ['insert' => Js::concat($lastInsert, $newInsert)];
                    if (self::objectAttributes($newOp)) {
                        $merged['attributes'] = $newOp['attributes'];
                    }
                    $this->ops[$index - 1] = $merged;
                    return $this;
                }
                $newRetain = $newOp['retain'] ?? null;
                $lastRetain = $lastOp['retain'] ?? null;
                if (Js::isNumber($newRetain) && Js::isNumber($lastRetain)) {
                    $merged = ['retain' => $lastRetain + $newRetain];
                    if (self::objectAttributes($newOp)) {
                        $merged['attributes'] = $newOp['attributes'];
                    }
                    $this->ops[$index - 1] = $merged;
                    return $this;
                }
            }
        }
        if ($index === count($this->ops)) {
            $this->ops[] = $newOp;
        } else {
            array_splice($this->ops, $index, 0, [$newOp]);
        }
        return $this;
    }

    /** Removes a plain retain at the end (it changes nothing). */
    public function chop(): static
    {
        $n = count($this->ops);
        if ($n > 0) {
            $lastOp = $this->ops[$n - 1];
            if (Js::isNumber($lastOp['retain'] ?? null) && !Js::truthy(self::attrs($lastOp))) {
                array_pop($this->ops);
            }
        }
        return $this;
    }

    // --- list helpers ----------------------------------------------------------------

    /** @return \ArrayIterator<int, array<string, mixed>> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->ops);
    }

    /** The number of ops. */
    public function count(): int
    {
        return count($this->ops);
    }

    /**
     * The ops for which $predicate($op, $index) is true.
     *
     * @return list<array<string, mixed>>
     */
    public function filter(callable $predicate): array
    {
        $out = [];
        foreach ($this->ops as $i => $op) {
            if ($predicate($op, $i)) {
                $out[] = $op;
            }
        }
        return $out;
    }

    public function forEach(callable $fn): void
    {
        foreach ($this->ops as $i => $op) {
            $fn($op, $i);
        }
    }

    /** @return list<mixed> */
    public function map(callable $fn): array
    {
        $out = [];
        foreach ($this->ops as $i => $op) {
            $out[] = $fn($op, $i);
        }
        return $out;
    }

    /**
     * The ops split by $predicate: [those that pass, those that fail].
     *
     * @return array{list<array<string, mixed>>, list<array<string, mixed>>}
     */
    public function partition(callable $predicate): array
    {
        $passed = [];
        $failed = [];
        foreach ($this->ops as $op) {
            if ($predicate($op)) {
                $passed[] = $op;
            } else {
                $failed[] = $op;
            }
        }
        return [$passed, $failed];
    }

    public function reduce(callable $fn, mixed $initial): mixed
    {
        $acc = $initial;
        foreach ($this->ops as $i => $op) {
            $acc = $fn($acc, $op, $i);
        }
        return $acc;
    }

    /** How much the document's length changes: inserted minus deleted. */
    public function changeLength(): int|float
    {
        $length = 0;
        foreach ($this->ops as $op) {
            if (Js::truthy($op['insert'] ?? null)) {
                $length += Op::length($op);
            } elseif (Js::truthy($op['delete'] ?? null)) {
                $length -= $op['delete'];
            }
        }
        return $length;
    }

    /** The total length of all ops. */
    public function length(): int|float
    {
        $length = 0;
        foreach ($this->ops as $op) {
            $length += Op::length($op);
        }
        return $length;
    }

    /** The ops between two positions. */
    public function slice(int|float $start = 0, int|float $end = INF): self
    {
        $ops = [];
        $iter = new OpIterator($this->ops);
        $index = 0;
        while ($index < $end && $iter->hasNext()) {
            if ($index < $start) {
                $nextOp = $iter->next($start - $index);
            } else {
                $nextOp = $iter->next($end - $index);
                $ops[] = $nextOp;
            }
            $index += Op::length($nextOp);
        }
        return self::wrap($ops);
    }

    // --- operations ------------------------------------------------------------------

    /** This change followed by $other, as one change. */
    public function compose(mixed $other): self
    {
        $thisIter = new OpIterator($this->ops);
        $otherIter = new OpIterator(self::opsOf($other));
        $ops = [];
        $firstOther = $otherIter->peek();
        if ($firstOther !== null && Js::isNumber($firstOther['retain'] ?? null)
            && ($firstOther['attributes'] ?? null) === null) {
            $firstLeft = $firstOther['retain'];
            while ($thisIter->peekType() === 'insert' && $thisIter->peekLength() <= $firstLeft) {
                $firstLeft -= $thisIter->peekLength();
                $ops[] = $thisIter->next();
            }
            if ($firstOther['retain'] - $firstLeft > 0) {
                $otherIter->next($firstOther['retain'] - $firstLeft);
            }
        }
        $delta = self::wrap($ops);
        while ($thisIter->hasNext() || $otherIter->hasNext()) {
            if ($otherIter->peekType() === 'insert') {
                $delta->push($otherIter->next());
            } elseif ($thisIter->peekType() === 'delete') {
                $delta->push($thisIter->next());
            } else {
                $length = min($thisIter->peekLength(), $otherIter->peekLength());
                $thisOp = $thisIter->next($length);
                $otherOp = $otherIter->next($length);
                $otherRetain = self::field($otherOp, 'retain');
                if (Js::truthy($otherRetain)) {
                    $newOp = [];
                    $thisRetain = self::field($thisOp, 'retain');
                    if (Js::isNumber($thisRetain)) {
                        $newOp['retain'] = Js::isNumber($otherRetain) ? $length : $otherRetain;
                    } elseif (Js::isNumber($otherRetain)) {
                        if (self::missing($thisRetain)) {
                            $newOp['insert'] = self::field($thisOp, 'insert');
                        } else {
                            $newOp['retain'] = $thisRetain;
                        }
                    } else {
                        $action = self::missing($thisRetain) ? 'insert' : 'retain';
                        [$embedType, $thisData, $otherData] = self::embedTypeAndData(
                            self::field($thisOp, $action),
                            $otherRetain
                        );
                        $handler = self::getHandler($embedType);
                        $newOp[$action] = self::embed($embedType, $handler->compose($thisData, $otherData, $action === 'retain'));
                    }
                    // Keep null when composing with a retain, drop it for inserts.
                    $attributes = AttributeMap::composeJs(
                        self::attrs($thisOp),
                        self::attrs($otherOp),
                        Js::isNumber($thisRetain)
                    );
                    if (Js::truthy($attributes)) {
                        $newOp['attributes'] = $attributes;
                    }
                    $delta->push($newOp);
                    // Shortcut when the rest of other is just retain.
                    if (!$otherIter->hasNext() && Js::deepEqual($delta->ops[count($delta->ops) - 1], $newOp)) {
                        $rest = self::wrap($thisIter->rest());
                        return $delta->concat($rest)->chop();
                    }
                } elseif (Js::isNumber($otherOp['delete'] ?? null)
                    && (Js::isNumber($thisOp['retain'] ?? null) || Js::isObject($thisOp['retain'] ?? null))) {
                    // Other op should be a delete; we could be an insert or a retain.
                    // An insert followed by a delete cancels out.
                    $delta->push($otherOp);
                }
            }
        }
        return $delta->chop();
    }

    /** This delta's ops followed by $other's. */
    public function concat(mixed $other): self
    {
        $otherOps = self::opsOf($other);
        $delta = self::wrap($this->ops);
        if ($otherOps !== []) {
            $delta->push($otherOps[0]);
            array_push($delta->ops, ...array_slice($otherOps, 1));
        }
        return $delta;
    }

    /**
     * The change that turns this document into $other (both must be inserts only).
     *
     * $cursor is an optional hint for the text diff, as in quill-delta: the
     * cursor index in this document, or ['oldRange' => ['index' => .., 'length' => ..],
     * 'newRange' => [...]] for the selection before and after.
     */
    public function diff(mixed $other, mixed $cursor = null): self
    {
        if ($other === $this) {
            return new self();
        }
        $otherOps = self::opsOf($other);
        $text1 = self::textOf($this->ops, 'with');
        $text2 = self::textOf($otherOps, 'on');
        $retDelta = new self();
        $diffResult = FastDiff::diffUnits($text1, $text2, $cursor, true);
        $thisIter = new OpIterator($this->ops);
        $otherIter = new OpIterator($otherOps);
        foreach ($diffResult as [$kind, $text]) {
            $length = strlen($text) >> 1;
            while ($length > 0) {
                $opLength = 0;
                switch ($kind) {
                    case FastDiff::INSERT:
                        $opLength = min($otherIter->peekLength(), $length);
                        $retDelta->push($otherIter->next($opLength));
                        break;
                    case FastDiff::DELETE:
                        $opLength = min($length, $thisIter->peekLength());
                        $thisIter->next($opLength);
                        $retDelta->delete($opLength);
                        break;
                    case FastDiff::EQUAL:
                        $opLength = min($thisIter->peekLength(), $otherIter->peekLength(), $length);
                        $thisOp = $thisIter->next($opLength);
                        $otherOp = $otherIter->next($opLength);
                        if (Js::deepEqual(self::field($thisOp, 'insert'), self::field($otherOp, 'insert'))) {
                            $retDelta->retain($opLength, AttributeMap::diffJs(self::attrs($thisOp), self::attrs($otherOp)));
                        } else {
                            $retDelta->push($otherOp)->delete($opLength);
                        }
                        break;
                }
                $length -= $opLength;
            }
        }
        return $retDelta->chop();
    }

    /**
     * Calls $fn($line, $attributes, $index) for each line of a document:
     * $line is a Delta, $attributes are the line's own (block) attributes,
     * from its newline ([] when it has none). Return false from $fn to stop.
     */
    public function eachLine(callable $fn, string $newline = "\n"): void
    {
        $iter = new OpIterator($this->ops);
        $line = new self();
        $i = 0;
        $unitNewline = Js::toUnits($newline);
        while ($iter->hasNext()) {
            if ($iter->peekType() !== 'insert') {
                return;
            }
            $thisOp = $iter->peek();
            $start = Op::length($thisOp) - $iter->peekLength();
            $insert = $thisOp['insert'] ?? null;
            if (is_string($insert)) {
                $found = Js::unitIndexOf(Js::toUnits($insert), $unitNewline, (int) $start);
                $index = $found === -1 ? -1 : $found - $start;
            } else {
                $index = -1;
            }
            if ($index < 0) {
                $line->push($iter->next());
            } elseif ($index > 0) {
                $line->push($iter->next($index));
            } else {
                $attributes = $iter->next(1)['attributes'] ?? null;
                if ($fn($line, Js::truthy($attributes) ? $attributes : [], $i) === false) {
                    return;
                }
                $i++;
                $line = new self();
            }
        }
        if ($line->length() > 0) {
            $fn($line, [], $i);
        }
    }

    /** The change that undoes this one, given the document it was applied to. */
    public function invert(mixed $base): self
    {
        $baseDelta = $base instanceof self ? $base : new self($base);
        $inverted = new self();
        $baseIndex = 0;
        foreach ($this->ops as $op) {
            $retain = self::field($op, 'retain');
            $delete = $op['delete'] ?? null;
            if (Js::truthy($op['insert'] ?? null)) {
                $inverted->delete(Op::length($op));
            } elseif (Js::isNumber($retain) && ($op['attributes'] ?? null) === null) {
                $inverted->retain($retain);
                $baseIndex += $retain;
            } elseif (Js::truthy($delete) || Js::isNumber($retain)) {
                $length = Js::truthy($delete) ? $delete : $retain;
                foreach ($baseDelta->slice($baseIndex, $baseIndex + $length)->ops as $baseOp) {
                    if (Js::truthy($delete)) {
                        $inverted->push($baseOp);
                    } elseif (Js::truthy($retain) && Js::truthy($op['attributes'] ?? null)) {
                        $inverted->retain(
                            Op::length($baseOp),
                            AttributeMap::invertJs(self::attrs($op), self::attrs($baseOp))
                        );
                    }
                }
                $baseIndex += $length;
            } elseif (Js::isObject($retain)) {
                $sliced = $baseDelta->slice($baseIndex, $baseIndex + 1);
                $baseOp = (new OpIterator($sliced->ops))->next();
                [$embedType, $opData, $baseOpData] = self::embedTypeAndData($retain, self::field($baseOp, 'insert'));
                $handler = self::getHandler($embedType);
                $inverted->retain(
                    self::embed($embedType, $handler->invert($opData, $baseOpData)),
                    AttributeMap::invertJs(self::attrs($op), self::attrs($baseOp))
                );
                $baseIndex += 1;
            }
        }
        return $inverted->chop();
    }

    /**
     * Changes $other (a Delta, or a position) to apply after this delta.
     *
     * Both deltas were made against the same document. With $priority, this
     * delta is taken to have happened first, so its inserts come first and its
     * attributes win.
     */
    public function transform(mixed $other, bool $priority = false): self|int|float
    {
        if (is_int($other) || is_float($other)) {
            return $this->transformPosition($other, $priority);
        }
        $thisIter = new OpIterator($this->ops);
        $otherIter = new OpIterator(self::opsOf($other));
        $delta = new self();
        while ($thisIter->hasNext() || $otherIter->hasNext()) {
            if ($thisIter->peekType() === 'insert' && ($priority || $otherIter->peekType() !== 'insert')) {
                $delta->retain(Op::length($thisIter->next()));
            } elseif ($otherIter->peekType() === 'insert') {
                $delta->push($otherIter->next());
            } else {
                $length = min($thisIter->peekLength(), $otherIter->peekLength());
                $thisOp = $thisIter->next($length);
                $otherOp = $otherIter->next($length);
                // Our delete makes their delete redundant or removes their retain.
                if (Js::truthy($thisOp['delete'] ?? null)) {
                    continue;
                }
                if (Js::truthy($otherOp['delete'] ?? null)) {
                    $delta->push($otherOp);
                } else {
                    $thisData = self::field($thisOp, 'retain');
                    $otherData = self::field($otherOp, 'retain');
                    $transformed = Js::isObject($otherData) ? $otherData : $length;
                    if (Js::isObject($thisData) && Js::isObject($otherData)) {
                        $embedType = self::firstKey($thisData);
                        if ($embedType === self::firstKey($otherData)) {
                            $handler = self::getHandler((string) $embedType);
                            $transformed = self::embed($embedType, $handler->transform(
                                self::embedValue($thisData, $embedType),
                                self::embedValue($otherData, $embedType),
                                $priority
                            ));
                        }
                    }
                    // We retain either their retain or insert.
                    $attributes = AttributeMap::transformJs(self::attrs($thisOp), self::attrs($otherOp), $priority);
                    $delta->retain($transformed, Js::isObject($attributes) ? $attributes : null);
                }
            }
        }
        return $delta->chop();
    }

    /** Where position $index ends up after this change. */
    public function transformPosition(int|float $index, bool $priority = false): int|float
    {
        $iter = new OpIterator($this->ops);
        $offset = 0;
        while ($iter->hasNext() && $offset <= $index) {
            $length = $iter->peekLength();
            $nextType = $iter->peekType();
            $iter->next();
            if ($nextType === 'delete') {
                $index -= min($length, $index - $offset);
                continue;
            }
            if ($nextType === 'insert' && ($offset < $index || !$priority)) {
                $index += $length;
            }
            $offset += $length;
        }
        return $index;
    }

    // --- internals -------------------------------------------------------------------

    /**
     * The ops of a Delta, a list of ops, or an array or object with 'ops'.
     *
     * @return list<array<string, mixed>>
     */
    public static function opsOf(mixed $value): array
    {
        if ($value instanceof self) {
            return $value->ops;
        }
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }
        if (!is_array($value)) {
            return [];
        }
        if (!array_is_list($value)) {
            $ops = $value['ops'] ?? null;
            if ($ops instanceof self) {
                return $ops->ops;
            }
            if (!is_array($ops) || !array_is_list($ops)) {
                return [];
            }
            $value = $ops;
        }
        foreach ($value as $i => $op) {
            if ($op instanceof \stdClass) {
                $value[$i] = get_object_vars($op);
            }
        }
        return $value;
    }

    /** @param list<array<string, mixed>> $ops */
    private static function wrap(array $ops): self
    {
        $delta = new self();
        $delta->ops = $ops;
        return $delta;
    }

    private static function hasKeys(mixed $attributes): bool
    {
        return Js::isObject($attributes) && Js::keys($attributes) !== [];
    }

    /** @param array<string, mixed> $op */
    private static function attrs(array $op): mixed
    {
        return array_key_exists('attributes', $op) ? $op['attributes'] : Undefined::value();
    }

    /** @param array<string, mixed> $op */
    private static function field(array $op, string $key): mixed
    {
        return array_key_exists($key, $op) ? $op[$key] : Undefined::value();
    }

    private static function missing(mixed $value): bool
    {
        return $value === null || $value instanceof Undefined;
    }

    /** @param array<string, mixed> $op */
    private static function objectAttributes(array $op): bool
    {
        return array_key_exists('attributes', $op) && ($op['attributes'] === null || Js::isObject($op['attributes']));
    }

    /** @param list<array<string, mixed>> $ops */
    private static function textOf(array $ops, string $prep): string
    {
        $out = '';
        foreach ($ops as $op) {
            $insert = $op['insert'] ?? null;
            if ($insert === null) {
                throw new QuillDeltaException("diff() called $prep non-document");
            }
            $out .= is_string($insert) ? Js::toUnits($insert) : "\x00\x00";
        }
        return $out;
    }

    /** {[embedType]: data}, kept an object even when the type looks like an index. */
    private static function embed(string $embedType, mixed $data): array|\stdClass
    {
        return Js::order([$embedType => $data]);
    }

    private static function firstKey(mixed $value): string|Undefined
    {
        $keys = Js::isObject($value) ? Js::keys($value) : [];
        return $keys === [] ? Undefined::value() : $keys[0];
    }

    private static function embedValue(mixed $value, string|Undefined $key): mixed
    {
        if ($key instanceof Undefined || !Js::isObject($value)) {
            return Undefined::value();
        }
        return Js::get($value, $key);
    }

    /** @return array{string, mixed, mixed} */
    private static function embedTypeAndData(mixed $a, mixed $b): array
    {
        if (!Js::isObject($a)) {
            throw new QuillDeltaException('cannot retain a ' . Js::typeof($a));
        }
        if (!Js::isObject($b)) {
            throw new QuillDeltaException('cannot retain a ' . Js::typeof($b));
        }
        $embedType = self::firstKey($a);
        $otherType = self::firstKey($b);
        if ($embedType instanceof Undefined || $embedType === '' || $embedType !== $otherType) {
            throw new QuillDeltaException("embed types not matched: $embedType != $otherType");
        }
        return [$embedType, self::embedValue($a, $embedType), self::embedValue($b, $embedType)];
    }
}
