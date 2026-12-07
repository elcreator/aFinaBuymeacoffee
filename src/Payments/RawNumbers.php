<?php

namespace Elcreator\aFinaBuymeacoffee\Payments;

/**
 * Reads the number literals of the top-level `data` object straight from the raw JSON text.
 * Money must never pass through a PHP float, so the digits are taken as written ("15.0", "1e2").
 * The body is already known to be valid JSON; on any surprise the result is simply empty.
 */
final class RawNumbers
{
    private const NUMBER = '/\G-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?/';

    private int $i = 0;

    private function __construct(private string $s)
    {
    }

    /**
     * @param list<string> $keys
     * @return array<string, string> member name => literal, for members that are JSON numbers
     */
    public static function dataLiterals(string $raw, array $keys): array
    {
        try {
            return (new self($raw))->root($keys);
        } catch (\Throwable) {
            return [];
        }
    }

    /** Decimal text of a JSON number literal, without exponent; null when it cannot be expanded safely. */
    public static function toDecimal(string $literal): ?string
    {
        if (!preg_match('/^(-?)(\d+)(?:\.(\d+))?(?:[eE]([+-]?\d+))?$/D', $literal, $m)) {
            return null;
        }

        $exp = (int) ($m[4] ?? 0);

        if (abs($exp) > 30) {
            return null;
        }

        $digits = $m[2] . ($m[3] ?? '');
        $point = strlen($m[2]) + $exp;

        if ($point <= 0) {
            $digits = str_repeat('0', 1 - $point) . $digits;
            $point = 1;
        } elseif ($point > strlen($digits)) {
            $digits = str_pad($digits, $point, '0');
        }

        $int = substr($digits, 0, $point);
        $frac = substr($digits, $point);

        return $m[1] . ($int === '' ? '0' : $int) . ($frac === '' ? '' : '.' . $frac);
    }

    /** @param list<string> $keys */
    private function root(array $keys): array
    {
        $found = [];
        $this->ws();
        $this->expect('{');

        foreach ($this->members() as $key) {
            if ($key === 'data' && $this->peek() === '{') {
                $this->i++;
                $found = [];

                foreach ($this->members() as $name) {
                    if (in_array($name, $keys, true) && preg_match(self::NUMBER, $this->s, $m, 0, $this->i)) {
                        $found[$name] = $m[0];
                    }

                    $this->skip();
                }
            } else {
                $this->skip();
            }
        }

        return $found;
    }

    /**
     * Yields each member name of the object being read and leaves the cursor at its value;
     * the caller must consume the value. Ends after the closing brace.
     *
     * @return \Generator<int, string>
     */
    private function members(): \Generator
    {
        $this->ws();

        if ($this->peek() === '}') {
            $this->i++;

            return;
        }

        while (true) {
            $this->ws();
            $key = $this->string();
            $this->ws();
            $this->expect(':');
            $this->ws();
            yield $key;
            $this->ws();

            if ($this->peek() === ',') {
                $this->i++;
                continue;
            }

            $this->expect('}');

            return;
        }
    }

    private function skip(): void
    {
        $this->ws();
        $c = $this->peek();

        if ($c === '"') {
            $this->string();
        } elseif ($c === '{') {
            $this->i++;

            foreach ($this->members() as $ignored) {
                $this->skip();
            }
        } elseif ($c === '[') {
            $this->i++;
            $this->ws();

            if ($this->peek() === ']') {
                $this->i++;

                return;
            }

            while (true) {
                $this->skip();
                $this->ws();

                if ($this->peek() === ',') {
                    $this->i++;
                    continue;
                }

                $this->expect(']');

                return;
            }
        } else {
            $len = strcspn($this->s, ",}] \t\r\n", $this->i);

            if ($len === 0) {
                throw new \RuntimeException('Unexpected token.');
            }

            $this->i += $len;
        }
    }

    private function string(): string
    {
        $start = $this->i;
        $this->expect('"');

        while (true) {
            $c = $this->s[$this->i] ?? throw new \RuntimeException('Unterminated string.');
            $this->i++;

            if ($c === '\\') {
                $this->i++;
            } elseif ($c === '"') {
                break;
            }
        }

        return (string) json_decode(substr($this->s, $start, $this->i - $start));
    }

    private function ws(): void
    {
        $this->i += strspn($this->s, " \t\r\n", $this->i);
    }

    private function peek(): string
    {
        return $this->s[$this->i] ?? '';
    }

    private function expect(string $c): void
    {
        if ($this->peek() !== $c) {
            throw new \RuntimeException('Unexpected character.');
        }

        $this->i++;
    }
}
