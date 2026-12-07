<?php

namespace Splicewire\Beam\Codegen\Polyglot\Rust;

/**
 * A constant as Rust source. Every literal is ASCII, because {@see Layout} measures a line in bytes, and every number
 * carries its type, so a literal reads the same wherever it is passed.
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
                default => self::printable($character) ? $character : sprintf('\\u{%x}', mb_ord($character, 'UTF-8')),
            };
        }

        return '"'.$out.'"';
    }

    public static function int(int $value): string
    {
        return $value.'_i64';
    }

    /** A float literal: `0.5_f64`. Null when PHP writes the number in a form Rust does not read as written, such as an exponent. */
    public static function float(int|float $value): ?string
    {
        $text = is_int($value) ? $value.'.0' : json_encode($value, JSON_PRESERVE_ZERO_FRACTION);

        return is_string($text) && preg_match('/^-?\d+\.\d+$/', $text) === 1 ? $text.'_f64' : null;
    }

    public static function bool(bool $value): string
    {
        return $value ? 'true' : 'false';
    }

    private static function printable(string $character): bool
    {
        return strlen($character) === 1 && ord($character) >= 0x20 && ord($character) <= 0x7E;
    }
}
