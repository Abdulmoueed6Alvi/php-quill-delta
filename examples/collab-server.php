<?php

// A small collaborative editing server, the way Quill apps usually build one
// (in Laravel this would sit behind a broadcast channel; in Symfony, Mercure).
//
// Every Quill editor sends its changes as deltas, each made against the
// version of the document the editor had. The server transforms a late change
// over the changes that got in first, applies it, and sends the transformed
// change to the other editors. Run it to see two editors typing at once end up
// with the same text:
//
//   php examples/collab-server.php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use QuillDelta\Delta;

// The document on the server and the changes that made it.
final class Document
{
    /** @var list<Delta> change i turned version i into i + 1 */
    public array $history = [];

    public function __construct(public Delta $content)
    {
    }

    public function version(): int
    {
        return count($this->history);
    }

    /**
     * Applies a change made against $baseVersion; returns it as applied and the new version.
     *
     * @return array{Delta, int}
     */
    public function submit(Delta $change, int $baseVersion): array
    {
        foreach (array_slice($this->history, $baseVersion) as $applied) {
            // $applied got here first, so it has priority
            $change = $applied->transform($change, true);
        }
        $this->content = $this->content->compose($change);
        $this->history[] = $change;
        return [$change, $this->version()];
    }
}

// One person's editor.
final class Editor
{
    /** @var list<Delta> changes the server has not seen yet */
    public array $pending = [];

    public function __construct(public string $name, public Delta $content, public int $version)
    {
    }

    public function type(Delta $change): void
    {
        $this->content = $this->content->compose($change);
        $this->pending[] = $change;
    }

    // A change from someone else that the server applied before ours.
    public function receive(Delta $change, int $version): void
    {
        // Move the incoming change past our own changes the server has not
        // seen yet, and move ours past it, so both sides line up.
        foreach ($this->pending as $i => $mine) {
            [$change, $this->pending[$i]] = [$mine->transform($change, false), $change->transform($mine, true)];
        }
        $this->content = $this->content->compose($change);
        $this->version = $version;
    }
}

$server = new Document((new Delta())->insert("Hello world\n"));
$ada = new Editor('Ada', $server->content, $server->version());
$bob = new Editor('Bob', $server->content, $server->version());

// Both type at the same time, against version 0.
$ada->type((new Delta())->retain(5)->insert(' there'));
$bob->type((new Delta())->retain(11)->insert('!', ['bold' => true]));

// Ada's change reaches the server first.
[$applied, $version] = $server->submit(array_shift($ada->pending), $ada->version);
$ada->version = $version;
$bob->receive($applied, $version);

// Then Bob's. Bob has already moved it past Ada's change, so he sends it
// against version 1. (A change sent against version 0 would work too: the
// server transforms it over everything newer than its base version.)
[$applied, $version] = $server->submit(array_shift($bob->pending), $bob->version);
$bob->version = $version;
$ada->receive($applied, $version);

foreach ([$ada, $bob] as $who) {
    echo str_pad($who->name, 4), " sees {$who->content->toJson()}\n";
}
echo "server has {$server->content->toJson()}\n";
if (!$ada->content->equals($bob->content) || !$bob->content->equals($server->content)) {
    fwrite(STDERR, "editors disagree\n");
    exit(1);
}

$lines = [];
$server->content->eachLine(function (Delta $line) use (&$lines): void {
    $lines[] = implode('', array_filter(array_column($line->ops, 'insert'), 'is_string'));
});
echo 'lines: ', json_encode($lines), "\n";
