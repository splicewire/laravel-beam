<?php

namespace Splicewire\Beam\Codegen\Polyglot\Go;

/**
 * A constant as Go source. Every literal is ASCII, and an integer carries its type: an untyped constant becomes an
 * `int` where the parameter is `any`, which is 32 bits wide on some platforms, so one rule is used in every position.
 */
final class Literal
{
    /** A string literal: `"two_stem"`. Anything outside printable ASCII is written as an escape. */
    public static function string(string $text): string
    {
        $out = '';

        foreach (mb_str_split($text, 1, 'UTF-8') as $character) {
            $out .= match ($character) {
                '\\' => '\\\\',
                '"' => '\\"',
                "\n" => '\\n',
                "\r" => '\\r',
                "\t" => '\\t',
                default => self::printable($character) ? $character : self::escape($character),
            };
        }

        return '"'.$out.'"';
    }

    public static function int(int $value): string
    {
        return 'int64('.$value.')';
    }

    /**
     * A float literal: `0.5`, which Go reads as a `float64`. Null when no Go constant is the number: NaN, an infinity,
     * and negative zero, which Go reads as zero.
     */
    public static function float(int|float $value): ?string
    {
        $text = is_int($value) ? $value.'.0' : json_encode($value, JSON_PRESERVE_ZERO_FRACTION);

        return is_string($text) && $text !== '-0.0' && preg_match('/^-?\d+(\.\d+)?([eE][+-]?\d+)?$/D', $text) === 1 ? $text : null;
    }

    public static function bool(bool $value): string
    {
        return $value ? 'true' : 'false';
    }

    private static function printable(string $character): bool
    {
        return strlen($character) === 1 && ord($character) >= 0x20 && ord($character) <= 0x7E;
    }

    /** A character by its code point. A byte that is not UTF-8 is written as the replacement character. */
    private static function escape(string $character): string
    {
        $code = mb_check_encoding($character, 'UTF-8') ? mb_ord($character, 'UTF-8') : 0xFFFD;

        return $code <= 0xFFFF ? sprintf('\\u%04x', $code) : sprintf('\\U%08x', $code);
    }
}
