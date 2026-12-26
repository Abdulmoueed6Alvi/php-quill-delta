<?php

declare(strict_types=1);

namespace QuillDelta;

/**
 * Walks a list of ops, handing out pieces of a given length.
 */
final class OpIterator
{
    public int $index = 0;
    public int|float $offset = 0;

    /** @param list<array<string, mixed>> $ops */
    public function __construct(public array $ops)
    {
    }

    public function hasNext(): bool
    {
        return $this->peekLength() < INF;
    }

    /**
     * The next op, or the next $length units of it.
     *
     * @return array<string, mixed>
     */
    public function next(int|float|null $length = null): array
    {
        if ($length === null || $length == 0 || (is_float($length) && is_nan($length))) {
            $length = INF;
        }
        if ($this->index >= count($this->ops)) {
            return ['retain' => INF];
        }
        $nextOp = $this->ops[$this->index];
        $offset = $this->offset;
        $opLength = Op::length($nextOp);
        if ($length >= $opLength - $offset) {
            $length = $opLength - $offset;
            $this->index++;
            $this->offset = 0;
        } else {
            $this->offset += $length;
        }
        $delete = $nextOp['delete'] ?? null;
        if (is_int($delete) || is_float($delete)) {
            return ['delete' => $length];
        }
        $retOp = [];
        if (array_key_exists('attributes', $nextOp) && Js::truthy($nextOp['attributes'])) {
            $retOp['attributes'] = $nextOp['attributes'];
        }
        $retain = $nextOp['retain'] ?? null;
        if (is_int($retain) || is_float($retain)) {
            $retOp['retain'] = $length;
        } elseif (Js::isObject($retain)) {
            $retOp['retain'] = $retain;
        } else {
            $insert = array_key_exists('insert', $nextOp) ? $nextOp['insert'] : Undefined::value();
            $retOp['insert'] = is_string($insert)
                ? Js::u16slice($insert, (int) $offset, (int) ($offset + $length))
                : $insert;
        }
        return $retOp;
    }

    /** @return array<string, mixed>|null */
    public function peek(): ?array
    {
        return $this->ops[$this->index] ?? null;
    }

    public function peekLength(): int|float
    {
        return $this->index < count($this->ops) ? Op::length($this->ops[$this->index]) - $this->offset : INF;
    }

    public function peekType(): string
    {
        if ($this->index >= count($this->ops)) {
            return 'retain';
        }
        $op = $this->ops[$this->index];
        $delete = $op['delete'] ?? null;
        if (is_int($delete) || is_float($delete)) {
            return 'delete';
        }
        $retain = $op['retain'] ?? null;
        if (is_int($retain) || is_float($retain) || Js::isObject($retain)) {
            return 'retain';
        }
        return 'insert';
    }

    /** @return list<array<string, mixed>> */
    public function rest(): array
    {
        if (!$this->hasNext()) {
            return [];
        }
        if ($this->offset == 0) {
            return array_slice($this->ops, $this->index);
        }
        $offset = $this->offset;
        $index = $this->index;
        $next = $this->next();
        $rest = array_slice($this->ops, $this->index);
        $this->offset = $offset;
        $this->index = $index;
        return [$next, ...$rest];
    }
}
