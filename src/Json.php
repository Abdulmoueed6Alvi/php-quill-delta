<?php

declare(strict_types=1);

namespace QuillDelta;

/**
 * JSON text exactly as JavaScript's JSON.stringify and JSON.parse see it.
 *
 * decode() keeps what PHP's json_decode() loses: {} stays an object (a
 * \stdClass) rather than becoming [], an object with keys "0", "1"... stays
 * an object, lone UTF-16 surrogates ("\ud83d") survive, and integers that
 * JavaScript cannot hold exactly become floats. encode() writes numbers the
 * way JavaScript does (1e+21, 0.1, 2 for 2.0) and object keys in
 * JavaScript's order.
 */
final class Json
{
    private const ESCAPES = ['"' => '\\"', '\\' => '\\\\', "\x08" => '\\b', "\x0C" => '\\f', "\n" => '\\n',
        "\r" => '\\r', "\t" => '\\t'];

    private string $s;
    private int $pos = 0;
    private int $len;

    private function __construct(string $text)
    {
        $this->s = $text;
        $this->len = strlen($text);
    }

    // --- writing -----------------------------------------------------------------

    /** JSON text for a value, as JSON.stringify writes it. */
    public static function encode(mixed $value): string
    {
        $out = '';
        self::write($value, $out);
        return $out;
    }

    /** A float as JavaScript's Number.prototype.toString formats it. */
    public static function number(int|float $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_nan($value) || is_infinite($value)) {
            return 'null';
        }
        if ($value == 0.0) {
            return '0';
        }
        $sign = $value < 0 ? '-' : '';
        $abs = abs($value);
        $repr = '';
        for ($p = 1; $p <= 17; $p++) {
            $repr = sprintf('%.' . ($p - 1) . 'e', $abs);
            if ((float) $repr === $abs) {
                break;
            }
        }
        [$mantissa, $exp] = explode('e', $repr);
        $digits = rtrim(str_replace('.', '', $mantissa), '0');
        if ($digits === '') {
            $digits = '0';
        }
        $k = strlen($digits);
        $n = (int) $exp + 1;
        if ($k <= $n && $n <= 21) {
            $body = $digits . str_repeat('0', $n - $k);
        } elseif ($n > 0 && $n <= 21) {
            $body = substr($digits, 0, $n) . '.' . substr($digits, $n);
        } elseif ($n > -6 && $n <= 0) {
            $body = '0.' . str_repeat('0', -$n) . $digits;
        } else {
            $e = $n - 1;
            $eStr = $e < 0 ? '-' . (-$e) : '+' . $e;
            $body = $k === 1 ? $digits . 'e' . $eStr : $digits[0] . '.' . substr($digits, 1) . 'e' . $eStr;
        }
        return $sign . $body;
    }

    private static function write(mixed $value, string &$out): void
    {
        if ($value === null || $value instanceof Undefined) {
            $out .= 'null';
        } elseif ($value === true) {
            $out .= 'true';
        } elseif ($value === false) {
            $out .= 'false';
        } elseif (is_string($value)) {
            self::writeString($value, $out);
        } elseif (is_int($value) || is_float($value)) {
            $out .= self::number($value);
        } elseif (is_array($value) && array_is_list($value)) {
            $out .= '[';
            foreach ($value as $i => $item) {
                if ($i > 0) {
                    $out .= ',';
                }
                self::write($item, $out);
            }
            $out .= ']';
        } elseif (is_array($value) || $value instanceof \stdClass) {
            $vars = is_array($value) ? $value : get_object_vars($value);
            $out .= '{';
            $first = true;
            foreach (Js::keys($value) as $k) {
                $item = $vars[$k];
                if ($item instanceof Undefined) {
                    continue;
                }
                if (!$first) {
                    $out .= ',';
                }
                $first = false;
                self::writeString($k, $out);
                $out .= ':';
                self::write($item, $out);
            }
            $out .= '}';
        } elseif ($value instanceof \JsonSerializable) {
            self::write($value->jsonSerialize(), $out);
        } else {
            throw new \InvalidArgumentException(get_debug_type($value) . ' cannot be written as JSON');
        }
    }

    /** A string as JSON.stringify writes it; lone surrogates (WTF-8) become \udxxx. */
    private static function writeString(string $str, string &$out): void
    {
        $out .= '"';
        if (Js::isAscii($str) || mb_check_encoding($str, 'UTF-8')) {
            $out .= self::escape($str);
        } else {
            $run = '';
            $n = strlen($str);
            $i = 0;
            while ($i < $n) {
                $b = ord($str[$i]);
                if ($b === 0xED && $i + 2 < $n && ord($str[$i + 1]) >= 0xA0 && ord($str[$i + 1]) <= 0xBF) {
                    $code = 0xD000 | ((ord($str[$i + 1]) & 0x3F) << 6) | (ord($str[$i + 2]) & 0x3F);
                    $out .= self::escape(mb_scrub($run, 'UTF-8')) . sprintf('\\u%04x', $code);
                    $run = '';
                    $i += 3;
                } else {
                    $run .= $str[$i];
                    $i++;
                }
            }
            $out .= self::escape(mb_scrub($run, 'UTF-8'));
        }
        $out .= '"';
    }

    private static function escape(string $s): string
    {
        return preg_replace_callback(
            '/["\\\\\x00-\x1f]/',
            static fn (array $m): string => self::ESCAPES[$m[0]] ?? sprintf('\\u%04x', ord($m[0])),
            $s
        ) ?? $s;
    }

    // --- reading -----------------------------------------------------------------

    /**
     * Reads JSON the way JSON.parse does. Objects become associative arrays,
     * or a \stdClass when PHP would mistake the array for a list ({} and
     * {"0": ...}); arrays become lists.
     *
     * @throws \JsonException on invalid JSON
     */
    public static function decode(string $text): mixed
    {
        $p = new self($text);
        $p->skipWs();
        $value = $p->readValue(0);
        $p->skipWs();
        if ($p->pos < $p->len) {
            $p->fail('unexpected data after the value');
        }
        return $value;
    }

    private function fail(string $message): never
    {
        throw new \JsonException("invalid JSON at offset {$this->pos}: $message");
    }

    private function skipWs(): void
    {
        $this->pos += strspn($this->s, " \t\n\r", $this->pos);
    }

    private function readValue(int $depth): mixed
    {
        if ($depth > 10000) {
            $this->fail('nested too deeply');
        }
        $c = $this->pos < $this->len ? $this->s[$this->pos] : '';
        return match (true) {
            $c === '{' => $this->readObject($depth),
            $c === '[' => $this->readArray($depth),
            $c === '"' => $this->readString(),
            $c === 't' => $this->literal('true', true),
            $c === 'f' => $this->literal('false', false),
            $c === 'n' => $this->literal('null', null),
            $c === '-' || ($c >= '0' && $c <= '9' && $c !== '') => $this->readNumber(),
            default => $this->fail('unexpected character'),
        };
    }

    private function literal(string $word, mixed $value): mixed
    {
        if (substr($this->s, $this->pos, strlen($word)) !== $word) {
            $this->fail('invalid literal');
        }
        $this->pos += strlen($word);
        return $value;
    }

    private function readNumber(): int|float
    {
        if (preg_match('/\G-?(?:0|[1-9]\d*)(\.\d+)?([eE][+-]?\d+)?/', $this->s, $m, 0, $this->pos) !== 1) {
            $this->fail('invalid number');
        }
        $this->pos += strlen($m[0]);
        if (!isset($m[1]) || ($m[1] === '' && !isset($m[2]))) {
            $digits = ltrim($m[0], '-');
            if (strlen($digits) < 16 || (strlen($digits) === 16 && $digits <= '9007199254740991')) {
                return (int) $m[0];
            }
            return (float) $m[0];
        }
        return (float) $m[0];
    }

    private function readObject(int $depth): array|\stdClass
    {
        $this->pos++;
        $obj = [];
        $this->skipWs();
        if ($this->pos < $this->len && $this->s[$this->pos] === '}') {
            $this->pos++;
            return new \stdClass();
        }
        while (true) {
            $this->skipWs();
            if ($this->pos >= $this->len || $this->s[$this->pos] !== '"') {
                $this->fail('expected a string key');
            }
            $key = $this->readString();
            $this->skipWs();
            if ($this->pos >= $this->len || $this->s[$this->pos] !== ':') {
                $this->fail("expected ':'");
            }
            $this->pos++;
            $this->skipWs();
            $obj[$key] = $this->readValue($depth + 1);
            $this->skipWs();
            $c = $this->pos < $this->len ? $this->s[$this->pos] : '';
            $this->pos++;
            if ($c === ',') {
                continue;
            }
            if ($c === '}') {
                return array_is_list($obj) ? (object) $obj : $obj;
            }
            $this->pos--;
            $this->fail("expected ',' or '}'");
        }
    }

    /** @return list<mixed> */
    private function readArray(int $depth): array
    {
        $this->pos++;
        $arr = [];
        $this->skipWs();
        if ($this->pos < $this->len && $this->s[$this->pos] === ']') {
            $this->pos++;
            return $arr;
        }
        while (true) {
            $this->skipWs();
            $arr[] = $this->readValue($depth + 1);
            $this->skipWs();
            $c = $this->pos < $this->len ? $this->s[$this->pos] : '';
            $this->pos++;
            if ($c === ',') {
                continue;
            }
            if ($c === ']') {
                return $arr;
            }
            $this->pos--;
            $this->fail("expected ',' or ']'");
        }
    }

    private function readString(): string
    {
        $this->pos++;
        $out = '';
        while (true) {
            $plain = strcspn($this->s, "\"\\\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F"
                . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F", $this->pos);
            if ($plain > 0) {
                $out .= substr($this->s, $this->pos, $plain);
                $this->pos += $plain;
            }
            if ($this->pos >= $this->len) {
                $this->fail('unterminated string');
            }
            $c = $this->s[$this->pos++];
            if ($c === '"') {
                return $out;
            }
            if ($c !== '\\') {
                $this->pos--;
                $this->fail('control character in string');
            }
            $e = $this->pos < $this->len ? $this->s[$this->pos++] : '';
            switch ($e) {
                case '"':
                case '\\':
                case '/':
                    $out .= $e;
                    break;
                case 'b':
                    $out .= "\x08";
                    break;
                case 'f':
                    $out .= "\x0C";
                    break;
                case 'n':
                    $out .= "\n";
                    break;
                case 'r':
                    $out .= "\r";
                    break;
                case 't':
                    $out .= "\t";
                    break;
                case 'u':
                    $code = $this->hex4();
                    if ($code >= 0xD800 && $code <= 0xDBFF
                        && preg_match('/\G\\\\u[dD][c-fC-F]/', $this->s, $m, 0, $this->pos) === 1) {
                        $this->pos += 2;
                        $low = $this->hex4();
                        $out .= Js::utf8(0x10000 + (($code - 0xD800) << 10) + ($low - 0xDC00));
                    } else {
                        $out .= Js::utf8($code);
                    }
                    break;
                default:
                    $this->pos--;
                    $this->fail('invalid escape');
            }
        }
    }

    private function hex4(): int
    {
        $hex = substr($this->s, $this->pos, 4);
        if (strlen($hex) !== 4 || !ctype_xdigit($hex)) {
            $this->fail('invalid \\u escape');
        }
        $this->pos += 4;
        return (int) hexdec($hex);
    }
}
