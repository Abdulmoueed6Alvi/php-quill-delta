<?php

declare(strict_types=1);

namespace QuillDelta\Tests;

use PHPUnit\Framework\TestCase;
use QuillDelta\AttributeMap;
use QuillDelta\Delta;
use QuillDelta\EmbedHandler;
use QuillDelta\FastDiff;
use QuillDelta\Json;
use QuillDelta\Op;
use QuillDelta\OpIterator;
use QuillDelta\QuillDeltaException;

final class DeltaTest extends TestCase
{
    public function testBuildersMergeOps(): void
    {
        $d = (new Delta())->insert('a')->insert('b')->insert('c', ['bold' => true])->retain(2)->retain(3)
            ->delete(1)->delete(2)->insert('');
        $this->assertSame('{"ops":[{"insert":"ab"},{"insert":"c","attributes":{"bold":true}},{"retain":5},{"delete":3}]}', $d->toJson());
    }

    public function testInsertGoesBeforeADelete(): void
    {
        $d = (new Delta())->retain(1)->delete(2)->insert('x');
        $this->assertSame([['retain' => 1], ['insert' => 'x'], ['delete' => 2]], $d->ops);
    }

    public function testCompose(): void
    {
        $doc = (new Delta())->insert('Gandalf', ['bold' => true])->insert(' the ')->insert('Grey', ['color' => '#ccc']);
        $change = (new Delta())->retain(12)->delete(4)->insert('White', ['color' => '#fff']);
        $this->assertSame(
            '{"ops":[{"attributes":{"bold":true},"insert":"Gandalf"},{"insert":" the "},{"attributes":{"color":"#fff"},"insert":"White"}]}',
            $doc->compose($change)->toJson()
        );
    }

    public function testTransformAndTransformPosition(): void
    {
        $first = (new Delta())->retain(5)->insert(' there');
        $second = (new Delta())->retain(11)->insert('!', ['bold' => true]);
        $this->assertSame([['retain' => 17], ['attributes' => ['bold' => true], 'insert' => '!']], $first->transform($second, true)->ops);
        $this->assertSame(17, $first->transformPosition(11));
        $this->assertSame(17, $first->transform(11));
        $a = (new Delta())->insert('a');
        $b = (new Delta())->insert('b');
        $this->assertSame([['retain' => 1], ['insert' => 'b']], $a->transform($b, true)->ops);
        $this->assertSame([['insert' => 'b']], $a->transform($b, false)->ops);
    }

    public function testDiffAndInvertUndoTheChange(): void
    {
        $old = (new Delta())->insert("Hello world\n");
        $new = (new Delta())->insert('Hello ')->insert('brave', ['bold' => true])->insert(" new world\n");
        $change = $old->diff($new);
        $this->assertSame(
            '{"ops":[{"retain":6},{"attributes":{"bold":true},"insert":"brave"},{"insert":" new "}]}',
            $change->toJson()
        );
        $this->assertTrue($old->compose($change)->equals($new));
        $undo = $change->invert($old);
        $this->assertTrue($new->compose($undo)->equals($old));
        $this->assertSame([], $old->diff($old)->ops);
    }

    public function testDiffNeedsDocuments(): void
    {
        $this->expectException(QuillDeltaException::class);
        (new Delta())->insert('a')->diff((new Delta())->retain(1));
    }

    public function testLengthsCountUtf16CodeUnits(): void
    {
        $d = (new Delta())->insert('a😀b')->insert(['image' => 'x.png']);
        $this->assertSame(5, $d->length());
        $this->assertSame(4, Op::length(['insert' => 'a😀b']));
        $this->assertSame('{"ops":[{"insert":"😀"}]}', $d->slice(1, 3)->toJson());
        // Half an emoji is kept the way JavaScript keeps it.
        $this->assertSame('{"ops":[{"insert":"\ud83d"}]}', $d->slice(1, 2)->toJson());
        $this->assertSame('{"ops":[{"insert":"a😀b"}]}', $d->slice(0, 2)->concat($d->slice(2, 4))->toJson());
    }

    public function testJsonRoundTripKeepsWhatPhpWouldLose(): void
    {
        $json = '{"ops":[{"insert":{"formula":{}}},{"insert":"x","attributes":{"0":"a"}},{"insert":"\ud83d"},'
            . '{"retain":1e21},{"insert":"y","attributes":{"size":1.5,"n":12345678901234567890}}]}';
        $this->assertSame(
            '{"ops":[{"insert":{"formula":{}}},{"insert":"x","attributes":{"0":"a"}},{"insert":"\ud83d"},'
            . '{"retain":1e+21},{"insert":"y","attributes":{"size":1.5,"n":12345678901234567000}}]}',
            Delta::fromJson($json)->toJson()
        );
        $this->assertSame('[0.1,1e-7,100,-2.5,null]', Json::encode([0.1, 1e-7, 100.0, -2.5, NAN]));
    }

    public function testReadsJsonDecodedEitherWay(): void
    {
        $json = '{"ops":[{"insert":"Hi","attributes":{"bold":true}},{"insert":"\n"}]}';
        $change = (new Delta())->retain(2, ['bold' => null]);
        $expected = '{"ops":[{"insert":"Hi\n"}]}';
        $this->assertSame($expected, (new Delta(json_decode($json, true)))->compose($change)->toJson());
        $this->assertSame($expected, (new Delta(json_decode($json)))->compose($change)->toJson());
        $this->assertSame($expected, (new Delta(json_decode($json, true)['ops']))->compose($change)->toJson());
        $this->assertSame(json_decode($expected, true), json_decode(json_encode(Delta::fromJson($json)->compose($change)), true));
    }

    public function testEachLine(): void
    {
        $doc = (new Delta())->insert('Title')->insert("\n", ['header' => 1])->insert('Body ')
            ->insert(['image' => 'a.png'])->insert("\nTail");
        $seen = [];
        $doc->eachLine(function (Delta $line, array $attributes, int $index) use (&$seen): void {
            $seen[] = [$line->toJson(), $attributes, $index];
        });
        $this->assertSame([
            ['{"ops":[{"insert":"Title"}]}', ['header' => 1], 0],
            ['{"ops":[{"insert":"Body "},{"insert":{"image":"a.png"}}]}', [], 1],
            ['{"ops":[{"insert":"Tail"}]}', [], 2],
        ], $seen);
        $count = 0;
        $doc->eachLine(function () use (&$count) {
            $count++;
            return false;
        });
        $this->assertSame(1, $count);
    }

    public function testEmbedHandlers(): void
    {
        Delta::registerEmbed('table', new class () implements EmbedHandler {
            public function compose(mixed $a, mixed $b, bool $keepNull): mixed
            {
                return (new Delta($a))->compose(new Delta($b))->ops;
            }

            public function invert(mixed $a, mixed $b): mixed
            {
                return (new Delta($a))->invert(new Delta($b))->ops;
            }

            public function transform(mixed $a, mixed $b, bool $priority): mixed
            {
                return (new Delta($a))->transform(new Delta($b), $priority)->ops;
            }
        });
        try {
            $doc = (new Delta())->insert(['table' => [['insert' => 'a1']]]);
            $change = (new Delta())->retain(['table' => [['retain' => 2], ['insert' => '!']]]);
            $this->assertSame('{"ops":[{"insert":{"table":[{"insert":"a1!"}]}}]}', $doc->compose($change)->toJson());
            $this->assertSame('{"ops":[{"retain":{"table":[{"retain":2},{"delete":1}]}}]}', $change->invert($doc)->toJson());
        } finally {
            Delta::unregisterEmbed('table');
        }
        $this->expectException(QuillDeltaException::class);
        $this->expectExceptionMessage('no handlers for embed type "table"');
        (new Delta())->insert(['table' => []])->compose((new Delta())->retain(['table' => [['insert' => 'x']]]));
    }

    public function testAttributeMap(): void
    {
        $this->assertSame(['color' => 'red', 'bold' => true], AttributeMap::compose(['bold' => true], ['color' => 'red']));
        $this->assertNull(AttributeMap::compose(['bold' => true], ['bold' => null]));
        $this->assertSame(['bold' => null], AttributeMap::compose(['bold' => true], ['bold' => null], true));
        $this->assertSame(['bold' => null, 'italic' => true], AttributeMap::diff(['bold' => true], ['italic' => true]));
        $this->assertNull(AttributeMap::diff(['a' => [1, 2]], ['a' => [1, 2]]));
        $this->assertSame(['bold' => null], AttributeMap::invert(['bold' => true], []));
        $this->assertSame([], AttributeMap::invert(null, null));
        $this->assertSame(['color' => 'red'], AttributeMap::transform(['bold' => true], ['bold' => false, 'color' => 'red'], true));
        $this->assertSame(['bold' => false], AttributeMap::transform(['bold' => true], ['bold' => false], false));
    }

    public function testListHelpers(): void
    {
        $d = (new Delta())->insert('a')->insert(['image' => 'x'])->insert('b', ['bold' => true]);
        $this->assertCount(3, $d);
        $this->assertSame(3, $d->reduce(fn ($n, $op) => $n + Op::length($op), 0));
        $this->assertSame(['a', 'b'], array_values(array_filter($d->map(fn ($op) => is_string($op['insert']) ? $op['insert'] : null))));
        [$text, $other] = $d->partition(fn ($op) => is_string($op['insert']));
        $this->assertCount(2, $text);
        $this->assertCount(1, $other);
        $this->assertCount(1, $d->filter(fn ($op) => isset($op['attributes'])));
        $ops = [];
        foreach ($d as $op) {
            $ops[] = $op;
        }
        $this->assertSame($d->ops, $ops);
        $this->assertSame(2, (new Delta())->insert('abc')->delete(1)->changeLength());
    }

    public function testOpIterator(): void
    {
        $iter = new OpIterator([['insert' => 'Hello', 'attributes' => ['bold' => true]], ['retain' => 3], ['delete' => 4]]);
        $this->assertTrue($iter->hasNext());
        $this->assertSame('insert', $iter->peekType());
        $this->assertSame(['attributes' => ['bold' => true], 'insert' => 'He'], $iter->next(2));
        $this->assertSame(3, $iter->peekLength());
        $this->assertSame([['attributes' => ['bold' => true], 'insert' => 'llo'], ['retain' => 3], ['delete' => 4]], $iter->rest());
        $iter->next();
        $this->assertSame(['retain' => 3], $iter->next());
        $this->assertSame(['delete' => 4], $iter->next());
        $this->assertFalse($iter->hasNext());
        $this->assertSame(['retain' => INF], $iter->next());
    }

    public function testFastDiff(): void
    {
        $this->assertSame([[-1, 'Goo'], [1, 'Ba'], [0, 'd dog']], FastDiff::diff('Good dog', 'Bad dog'));
        $this->assertSame([[0, 'a'], [1, 'a'], [0, 'b']], FastDiff::diff('ab', 'aab', 1));
        $this->assertSame([[0, 'a😀'], [1, '😀'], [0, 'b']], FastDiff::diff('a😀b', 'a😀😀b'));
    }
}
