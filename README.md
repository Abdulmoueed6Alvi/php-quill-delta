# quill-delta for PHP

[![CI](https://github.com/Abdulmoueed6Alvi/php-quill-delta/actions/workflows/ci.yml/badge.svg)](https://github.com/Abdulmoueed6Alvi/php-quill-delta/actions/workflows/ci.yml)

[Quill](https://quilljs.com)'s Delta format for PHP. Compose, transform, diff and invert the rich text
changes that Quill editors send, with the same results as
[quill-delta](https://github.com/slab/delta) 5.1.0, the library Quill 2 uses in the browser.

Typical use: a Laravel, Symfony or plain PHP backend for a Quill editor that has to apply changes to the
stored document, merge changes from several people typing at once, keep an undo history or find what
changed between two versions.

```php
use QuillDelta\Delta;

$doc = (new Delta())->insert('Gandalf', ['bold' => true])->insert(' the ')->insert('Grey', ['color' => '#ccc']);
$change = (new Delta())->retain(12)->delete(4)->insert('White', ['color' => '#fff']);

$doc = $doc->compose($change);
echo $doc->toJson(), "\n";
// {"ops":[{"attributes":{"bold":true},"insert":"Gandalf"},{"insert":" the "},
//         {"attributes":{"color":"#fff"},"insert":"White"}]}
```

- Behaves like **quill-delta 5.1.0**, including its text diff (a port of fast-diff 1.3.0). The test suite
  runs every case through quill-delta itself in Node and through this library, and the JSON results must
  be the same byte for byte. Before the first release, about 180,000 random calls matched.
- Lengths and positions count UTF-16 code units, as JavaScript does, so an index from the browser
  (a cursor, a selection, a `retain`) means the same here. `"😀"` has length 2.
- Ops are plain PHP arrays: `new Delta(json_decode($body, true))` reads what Quill sends (objects from
  `json_decode($body)` work too), and `$delta->toJson()` writes what `JSON.stringify(delta)` writes.
- No dependencies. PHP 8.1+ with mbstring.

Before this package, Packagist had Quill packages that turn deltas into HTML or Markdown and one that only
composes (from 2018), but nothing that transforms, diffs or inverts deltas.

## Install

```sh
composer require abdulmoueed6alvi/quill-delta
```

## Working with changes from Quill

In the browser, Quill gives you each change as a Delta:

```js
quill.on("text-change", (delta) => {
  fetch("/docs/1/changes", { method: "POST", body: JSON.stringify({ version, delta }) });
});
```

On the server, apply it to the stored document. In Laravel:

```php
use Illuminate\Http\Request;
use QuillDelta\Delta;

class ChangeController
{
    public function store(Request $request, Document $document)
    {
        $stored = Delta::fromJson($document->content);           // {"ops": [...]}
        $change = new Delta($request->input('delta'));
        $document->update(['content' => $stored->compose($change)->toJson()]);
    }
}
```

`new Delta()` takes a list of ops, an array or object with `ops`, or another Delta.

### Several people typing at once

Two changes made against the same version are merged with `transform`. The change that reached the
server first gets `$priority` true:

```php
$doc = (new Delta())->insert("Hello world\n");
$first = (new Delta())->retain(5)->insert(' there');                // reached the server first
$second = (new Delta())->retain(11)->insert('!', ['bold' => true]); // made against the same version

$secondAfter = $first->transform($second, true);   // [{"retain":17},{"attributes":{"bold":true},"insert":"!"}]
$doc = $doc->compose($first)->compose($secondAfter); // "Hello there world!\n"

echo $first->transformPosition(11), "\n";           // 17: where a cursor at 11 moves to
```

[examples/collab-server.php](examples/collab-server.php) is a small server and two editors that type at
the same time and end up with the same document (in Laravel it would sit behind a broadcast channel).

### Diff, undo and lines

```php
$old = (new Delta())->insert("Hello world\n");
$new = (new Delta())->insert('Hello ')->insert('brave', ['bold' => true])->insert(" new world\n");

$change = $old->diff($new);        // [{"retain":6},{"attributes":{"bold":true},"insert":"brave"},{"insert":" new "}]
$undo = $change->invert($old);     // $old->compose($change)->compose($undo) equals $old
assert($old->compose($change)->compose($undo)->equals($old));

$new->eachLine(function (Delta $line, array $attributes, int $index): void {
    echo $index, ': ', $line->toJson(), ' ', json_encode($attributes), "\n";
});
```

`eachLine` passes each line's own attributes (Quill keeps block formats such as headers and lists on the
newline; `[]` when there are none), which helps when you turn a document into HTML, Markdown or plain
text. Return `false` from the callback to stop early. `diff` takes the cursor hint that quill-delta takes
too: an index, or `['oldRange' => ['index' => 8, 'length' => 0], 'newRange' => ['index' => 18, 'length' => 0]]`.

### Embeds

Images, videos and other embeds are arrays: `insert(['image' => 'https://...'])`. To change an embed's
data with `retain` (as Quill does for tables), register a handler for its type:

```php
use QuillDelta\EmbedHandler;

final class TableHandler implements EmbedHandler
{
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
}

Delta::registerEmbed('table', new TableHandler());
```

## API

Everything quill-delta has, with the same names:

| quill-delta | this package |
| --- | --- |
| `new Delta(ops)` | `new QuillDelta\Delta($ops)` |
| `insert`, `delete`, `retain`, `push`, `chop` | the same |
| `compose`, `transform`, `transformPosition`, `diff`, `invert` | the same |
| `slice`, `concat`, `eachLine`, `length`, `changeLength` | the same |
| `filter`, `forEach`, `map`, `partition`, `reduce` | the same (callbacks get the op as an array); a Delta is also iterable and countable |
| `Delta.registerEmbed`, `unregisterEmbed`, `getHandler` | `Delta::registerEmbed` and so on, with an `EmbedHandler` |
| `AttributeMap.compose/diff/invert/transform` | `QuillDelta\AttributeMap::compose/diff/invert/transform` (they return plain arrays) |
| `Op.length`, `OpIterator` | `QuillDelta\Op::length`, `QuillDelta\OpIterator` (`hasNext`, `next`, `peek`, `peekLength`, `peekType`, `rest`) |

PHP extras: `Delta::fromJson`, `toJson`, `toArray`, `equals` (deep equality, as lodash's `isEqual`),
`json_encode($delta)`, `QuillDelta\FastDiff::diff($a, $b, $cursor, $cleanup)` (the text diff on its own)
and `QuillDelta\Json::encode/decode` (JSON exactly as JavaScript reads and writes it).

Where quill-delta throws an `Error` (a non-document in `diff`, an embed type with no handler, and so on),
this package throws `QuillDelta\QuillDeltaException` with the same message. As in JavaScript, `1` and
`true` are different values, while `1` and `1.0` are the same.

### JSON details

`Delta::fromJson()` and `toJson()` use their own JSON reader and writer, because PHP's `json_decode` and
`json_encode` lose things JavaScript keeps:

- `{}` (an empty embed, say) would come back as `[]`. `fromJson` reads it as an empty `stdClass`, and
  `toJson` writes it as `{}` again. The same goes for objects with keys `"0"`, `"1"`...
- Numbers are written as JavaScript writes them (`1e+21`, `0.1`, `2` for `2.0`), and integers too large
  for JavaScript become floats, as `JSON.parse` makes them.
- When a delta cuts an emoji in half (JavaScript strings allow that), the half is kept as its WTF-8
  bytes, so the string is not valid UTF-8. `toJson` writes it back as `\ud83d`, the way JavaScript does,
  and `fromJson` reads such text. `json_encode` refuses these strings, so use `toJson`.

`json_decode($json, true)` input works too; only those corner cases differ.

One thing to know from quill-delta itself: its text diff never finishes on some documents where a change
put text between the two halves of an emoji (in JavaScript it ends with a `RangeError`). Here `diff`
throws `QuillDeltaException` in the same cases. Quill itself never splits an emoji, so this only happens
with hand-made deltas.

## How it is tested against quill-delta

`tests/JsCompatTest.php` sends the same calls to quill-delta 5.1.0 in Node (`tests/js/compat.mjs`) and to
this library, and compares the JSON results as text: hand-picked cases, then random documents and changes
with text, emoji, attributes (with nulls), image embeds and embeds that hold their own Delta. Every
function is covered: compose, transform, transformPosition, diff with and without a cursor, invert,
slice, concat, eachLine, the builders, AttributeMap and fast-diff. Errors must match too.

```sh
composer install
cd tests/js && npm install && cd ../..
vendor/bin/phpunit
QUILLDELTA_SEEDS=1-100 vendor/bin/phpunit    # more random calls (about 500 per seed)
```

Without Node the comparison tests are skipped and the rest still run.

## Speed

Pure PHP, so slower than quill-delta on V8. On the machine the tests ran on (PHP 8.3), for a document of
about 6,000 characters: composing a small change takes about 0.6 ms, diffing two versions about 6 ms, and
transforming two small changes about 15 µs. Diffing two completely different texts of 3,000 characters is
the slow case: about 0.9 s (quill-delta: 0.18 s).

## License

MIT. The code ported from quill-delta keeps its BSD 3-Clause license (Copyright 2022, Slab, Inc.), and the
port of fast-diff keeps its Apache 2.0 license (from Google's diff-match-patch). See [NOTICE](NOTICE).

This package is not made by or affiliated with Slab or the Quill project.
