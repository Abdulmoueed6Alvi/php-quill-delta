<?php

declare(strict_types=1);

namespace QuillDelta\Tests\Support;

use QuillDelta\AttributeMap;
use QuillDelta\Delta;
use QuillDelta\EmbedHandler;
use QuillDelta\FastDiff;
use QuillDelta\Js;
use QuillDelta\Json;
use QuillDelta\QuillDeltaException;
use QuillDelta\Undefined;

/**
 * Runs the same calls through quill-delta 5.1.0 in Node (tests/js/compat.mjs)
 * and through this library, so the tests can compare the JSON results byte
 * for byte.
 */
final class Compat
{
    public const JS_DIR = __DIR__ . '/../js';

    public static function registerEmbed(): void
    {
        // The same handler as compat.mjs: embed data is itself a list of ops.
        Delta::registerEmbed('delta', new class () implements EmbedHandler {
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
    }

    /** The node binary, or null when node or tests/js/node_modules is missing. */
    public static function node(): ?string
    {
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            $path = $dir . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'node.exe' : 'node');
            if (is_file($path) && is_executable($path) && is_dir(self::JS_DIR . '/node_modules/quill-delta')) {
                return $path;
            }
        }
        if (getenv('QUILLDELTA_REQUIRE_JS') === '1') {
            throw new \RuntimeException('node and tests/js/node_modules are needed: cd tests/js && npm install');
        }
        return null;
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    public static function runJs(array $lines): array
    {
        $proc = proc_open(
            [self::node(), self::JS_DIR . '/compat.mjs'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($proc)) {
            throw new \RuntimeException('could not start node');
        }
        $input = implode("\n", $lines) . "\n";
        // Write and read at the same time so a large batch cannot deadlock.
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = '';
        $err = '';
        $written = 0;
        while (true) {
            if ($written < strlen($input)) {
                $n = fwrite($pipes[0], substr($input, $written, 65536));
                $written += $n === false ? 0 : $n;
                if ($written >= strlen($input)) {
                    fclose($pipes[0]);
                }
            }
            $out .= (string) stream_get_contents($pipes[1]);
            $err .= (string) stream_get_contents($pipes[2]);
            if (feof($pipes[1]) && feof($pipes[2])) {
                break;
            }
            usleep(2000);
        }
        $status = proc_close($proc);
        if ($status !== 0) {
            throw new \RuntimeException("compat.mjs failed: $err");
        }
        return explode("\n", rtrim($out, "\n"));
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    public static function runPhp(array $lines): array
    {
        return array_map([self::class, 'runLine'], $lines);
    }

    public static function runLine(string $line): string
    {
        try {
            return Json::encode(['ok' => self::runOne(Json::decode($line))]);
        } catch (QuillDeltaException $e) {
            if (str_contains($e->getMessage(), 'maximum recursion depth')) {
                return Json::encode(['error' => 'RangeError', 'message' => 'Maximum call stack size exceeded']);
            }
            return Json::encode(['error' => 'Error', 'message' => $e->getMessage()]);
        } catch (\TypeError $e) {
            return Json::encode(['error' => 'TypeError', 'message' => $e->getMessage()]);
        }
    }

    /** @param array<string, mixed> $call */
    private static function runOne(array $call): mixed
    {
        $d = static fn (mixed $x): Delta => new Delta($x);
        $a = $call['a'] ?? null;
        $b = $call['b'] ?? null;
        switch ($call['op']) {
            case 'build':
                $delta = new Delta();
                foreach ($call['calls'] as $c) {
                    $method = array_shift($c);
                    $delta->{$method}(...$c);
                }
                return $delta;
            case 'compose':
                return $d($a)->compose($d($b));
            case 'transform':
                return $d($a)->transform($d($b), (bool) ($call['priority'] ?? false));
            case 'transformPosition':
                return $d($a)->transformPosition($call['index'], (bool) ($call['priority'] ?? false));
            case 'diff':
                return $d($a)->diff($d($b), $call['cursor'] ?? null);
            case 'invert':
                return $d($a)->invert($d($b));
            case 'slice':
                return $d($a)->slice($call['start'], array_key_exists('end', $call) ? $call['end'] : INF);
            case 'concat':
                return $d($a)->concat($d($b));
            case 'length':
                return ['length' => $d($a)->length(), 'changeLength' => $d($a)->changeLength()];
            case 'chop':
                return $d($a)->chop();
            case 'eachLine':
                $lines = [];
                $stop = $call['stop'] ?? null;
                $d($a)->eachLine(static function (Delta $line, array|\stdClass $attributes, int $i) use (&$lines, $stop) {
                    $lines[] = [$line, $attributes === [] ? new \stdClass() : $attributes, $i];
                    return $stop !== null && $i >= $stop ? false : null;
                }, $call['newline'] ?? "\n");
                return $lines;
            case 'attr':
                $args = array_map(
                    static fn (mixed $x): mixed => $x === '__undefined__' ? Undefined::value() : $x,
                    $call['args']
                );
                $fn = [AttributeMap::class, $call['fn'] . 'Js'];
                $result = $fn(...$args);
                return ['r' => $result === null || $result instanceof Undefined ? 'undefined' : $result];
            case 'fastDiff':
                return FastDiff::diff($call['a'], $call['b'], $call['cursor'] ?? null, (bool) ($call['cleanup'] ?? false));
            case 'roundtrip':
                $doc = $d($a);
                $change = $d($b);
                $after = $doc->compose($change);
                $inverted = $change->invert($doc);
                return ['after' => $after, 'inverted' => $inverted, 'back' => $after->compose($inverted),
                    'diff' => $doc->diff($after)];
            default:
                throw new \InvalidArgumentException('unknown op ' . $call['op']);
        }
    }

    public static function same(string $php, string $js): bool
    {
        if ($php === $js) {
            return true;
        }
        // TypeError messages are V8's own wording; only the kind has to match.
        $p = Json::decode($php);
        $j = Json::decode($js);
        return is_array($p) && is_array($j) && ($p['error'] ?? null) === 'TypeError' && ($j['error'] ?? null) === 'TypeError';
    }

    /**
     * Compares PHP with quill-delta on the calls; returns a message for the
     * first difference, or null when all match.
     *
     * @param list<string> $lines
     */
    public static function check(array $lines): ?string
    {
        $js = self::runJs($lines);
        $php = self::runPhp($lines);
        if (count($js) !== count($php)) {
            return 'node returned ' . count($js) . ' results for ' . count($php) . ' calls';
        }
        $bad = [];
        foreach ($lines as $i => $line) {
            if (!self::same($php[$i], $js[$i])) {
                $bad[] = $i;
            }
        }
        if ($bad === []) {
            return null;
        }
        $i = $bad[0];
        return count($bad) . ' of ' . count($lines) . " calls differ from quill-delta; first:\ncall {$lines[$i]}\n"
            . "php  {$php[$i]}\njs   {$js[$i]}";
    }
}
