<?php

declare(strict_types=1);

namespace Lightit\Langfuse\Prompts;

use BackedEnum;
use Stringable;
use UnitEnum;

/**
 * A literal port of the Python SDK's `TemplateParser`: `{{ name }}` is replaced in one left-to-right
 * pass, so a value is never parsed again; a variable the caller didn't pass stays as written, and
 * anything that isn't a closed `{{...}}` pair (single braces, JSON, a stray `}}`) is left alone.
 */
final class TemplateParser
{
    private const OPENING = '{{';

    private const CLOSING = '}}';

    /**
     * @return list<string>
     */
    public static function variableNames(string $content): array
    {
        $names = [];
        $offset = 0;

        while (($variable = self::nextVariable($content, $offset)) !== null) {
            [$names[], , $offset] = $variable;
        }

        return $names;
    }

    /**
     * @param array<array-key, mixed>|null $data
     */
    public static function compile(string $content, array|null $data = null): string
    {
        if ($data === null) {
            return $content;
        }

        $compiled = '';
        $offset = 0;

        while (($variable = self::nextVariable($content, $offset)) !== null) {
            [$name, $start, $end] = $variable;
            $compiled .= substr($content, $offset, $start - $offset);
            $compiled .= array_key_exists($name, $data)
                ? self::stringify($data[$name])
                : substr($content, $start, $end - $start);
            $offset = $end;
        }

        return $compiled . substr($content, $offset);
    }

    /**
     * Python's `str(value)`, with `None` as an empty string. PHP cannot produce Python's repr of a
     * dict or list, so arrays and objects become JSON instead.
     */
    public static function stringify(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_string($value) => $value,
            is_bool($value) => $value ? 'True' : 'False',
            is_int($value) => (string) $value,
            is_float($value) => self::pythonFloat($value),
            $value instanceof BackedEnum => (string) $value->value,
            $value instanceof UnitEnum => $value->name,
            $value instanceof Stringable => (string) $value,
            is_array($value), is_object($value) => (string) json_encode(
                $value,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR,
            ),
            default => get_debug_type($value),
        };
    }

    /**
     * @return array{string, int, int}|null the name, where the opening brace starts and where the
     *                                       closing brace ends
     */
    private static function nextVariable(string $content, int $offset): array|null
    {
        $start = strpos($content, self::OPENING, $offset);

        if ($start === false) {
            return null;
        }

        $end = strpos($content, self::CLOSING, $start);

        if ($end === false) {
            return null;
        }

        $name = substr($content, $start + strlen(self::OPENING), $end - $start - strlen(self::OPENING));

        return [self::strip($name), $start, $end + strlen(self::CLOSING)];
    }

    /**
     * Python's `str.strip()`, which also strips Unicode spaces and the ASCII separators.
     */
    private static function strip(string $name): string
    {
        return preg_replace('/^[\s\x{0B}\x{1C}-\x{1F}\x{85}\p{Z}]+|[\s\x{0B}\x{1C}-\x{1F}\x{85}\p{Z}]+$/u', '', $name)
            ?? trim($name, " \t\n\r\x0B\f");
    }

    private static function pythonFloat(float $value): string
    {
        if (is_nan($value)) {
            return 'nan';
        }

        if (is_infinite($value)) {
            return $value > 0 ? 'inf' : '-inf';
        }

        if (floor($value) === $value && abs($value) < 1e16) {
            return sprintf('%.1f', $value);
        }

        $text = (string) $value;

        if (! str_contains($text, 'E')) {
            return $text;
        }

        [$mantissa, $exponent] = explode('E', $text);
        $sign = str_starts_with($exponent, '-') ? '-' : '+';

        return preg_replace('/\.0$/', '', $mantissa) . 'e' . $sign . str_pad(ltrim($exponent, '+-'), 2, '0', STR_PAD_LEFT);
    }
}
