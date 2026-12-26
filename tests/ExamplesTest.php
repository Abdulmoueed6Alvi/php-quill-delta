<?php

declare(strict_types=1);

namespace QuillDelta\Tests;

use PHPUnit\Framework\TestCase;

final class ExamplesTest extends TestCase
{
    public function testCollabServerExampleRuns(): void
    {
        $out = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../examples/collab-server.php') . ' 2>&1', $out, $status);
        $this->assertSame(0, $status, implode("\n", $out));
        $this->assertSame('lines: ["Hello there world!"]', end($out));
    }

    /** Runs every ```php block of the README in order, in one process. */
    public function testReadmeExamplesRun(): void
    {
        $readme = (string) file_get_contents(__DIR__ . '/../README.md');
        preg_match_all('/```php\n(.*?)```/s', $readme, $m);
        $this->assertNotEmpty($m[1]);
        $code = "<?php\nrequire " . var_export(__DIR__ . '/../vendor/autoload.php', true) . ";\n";
        foreach ($m[1] as $block) {
            if (str_contains($block, 'class ChangeController')) {
                continue; // needs Laravel
            }
            $code .= preg_replace('/^<\?php\s*/', '', $block) . "\n";
        }
        $file = tempnam(sys_get_temp_dir(), 'readme') . '.php';
        file_put_contents($file, $code);
        try {
            $out = [];
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1', $out, $status);
            $this->assertSame(0, $status, implode("\n", $out));
        } finally {
            unlink($file);
        }
    }
}
