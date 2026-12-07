<?php

namespace Splicewire\Beam\Codegen\Polyglot\Rust;

/**
 * The Rust identifier for each name of the surface.
 *
 * A name is read as words: it is split wherever a character is not an ASCII letter or digit, before a capital that
 * follows a small letter or a digit, and before the last capital of a run that a small letter follows. A digit stays
 * with the word before it. The words are joined the way Rust names the item: `snake_case` for a module, a method, a
 * field and an argument; `PascalCase` for a type and an enum's variant.
 *
 * Casing only moves case and underscores, so two names come out equal only when the resolver's fold of them is
 * equal, and the resolver stops on those. The marks added here keep that: a keyword is written raw, and a name that
 * cannot be raw, that a generated function uses for itself, or that begins with a digit takes an underscore.
 */
final class Names
{
    /** The strict and the reserved keywords of the 2024 edition that can be written raw: `r#type`. */
    private const array KEYWORDS = [
        'abstract', 'as', 'async', 'await', 'become', 'box', 'break', 'const', 'continue', 'do', 'dyn', 'else', 'enum',
        'extern', 'false', 'final', 'fn', 'for', 'gen', 'if', 'impl', 'in', 'let', 'loop', 'macro', 'match', 'mod', 'move',
        'mut', 'override', 'priv', 'pub', 'ref', 'return', 'static', 'struct', 'trait', 'true', 'try', 'type', 'typeof',
        'unsafe', 'unsized', 'use', 'virtual', 'where', 'while', 'yield',
    ];

    /** The keywords Rust does not accept raw. They take a trailing underscore. */
    private const array NEVER_RAW = ['crate', 'self', 'super'];

    /** The names a generated method or builder declares for itself. A positional argument with one takes a trailing underscore. */
    private const array LOCALS = ['found', 'input', 'refusal', 'request', 'response'];

    /** The types and constructors every generated file uses by their bare name. No generated type may take one. */
    private const array TAKEN = ['Box', 'Err', 'From', 'None', 'Ok', 'Option', 'Result', 'Self', 'Some', 'String', 'Vec'];

    /**
     * The words of a name, in lower case.
     *
     * @return list<string>
     */
    public static function words(string $name): array
    {
        $words = [];

        foreach (preg_split('/[^A-Za-z0-9]+/', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $chunk) {
            foreach (preg_split('/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', $chunk) ?: [] as $word) {
                $words[] = strtolower($word);
            }
        }

        return $words;
    }

    /** A domain's module: `guest_tokens`. Its file is {@see bare()} of this with `.rs`. */
    public static function module(string $domain, ?string $where = null): string
    {
        return self::lower($domain, $where);
    }

    /** A method of a service, and a request's builder. */
    public static function method(string $name, ?string $where = null): string
    {
        return self::lower($name, $where);
    }

    /** A field of a record or of an input. */
    public static function field(string $name, ?string $where = null): string
    {
        return self::lower($name, $where);
    }

    /** A positional argument of a method and of a builder. */
    public static function positional(string $name, ?string $where = null): string
    {
        $snake = self::snake($name, $where);

        return in_array($snake, self::LOCALS, true) ? $snake.'_' : self::lower($name, $where);
    }

    /** A record, an enum or a service. */
    public static function type(string $name, ?string $where = null): string
    {
        $pascal = self::pascal($name, $where);

        if (in_array($pascal, self::TAKEN, true)) {
            throw new Unemittable(UnemittableReason::ReservedName, $where, "The name [{$name}] would be the Rust type [{$pascal}], which every generated file already uses for something else.");
        }

        return $pascal;
    }

    /** A variant of an enum. `Unknown` is the variant every enum has for an undeclared value, and `Self` is the enum itself. */
    public static function variant(string $case, ?string $where = null): string
    {
        $pascal = self::pascal($case, $where);

        return in_array($pascal, ['Unknown', 'Self'], true) ? $pascal.'_' : $pascal;
    }

    public static function snake(string $name, ?string $where = null): string
    {
        return self::spelled(implode('_', self::words($name)), $name, $where);
    }

    public static function pascal(string $name, ?string $where = null): string
    {
        return self::spelled(implode('', array_map(ucfirst(...), self::words($name))), $name, $where);
    }

    /** Whether a word is one Rust keeps for itself, raw or not. A crate cannot be named by one. */
    public static function keyword(string $word): bool
    {
        return in_array($word, self::KEYWORDS, true) || in_array($word, self::NEVER_RAW, true);
    }

    /** An identifier without the mark that makes it raw: the name of a module's file, and a name inside a message. */
    public static function bare(string $identifier): string
    {
        return str_starts_with($identifier, 'r#') ? substr($identifier, 2) : $identifier;
    }

    private static function lower(string $name, ?string $where): string
    {
        $snake = self::snake($name, $where);

        return match (true) {
            in_array($snake, self::NEVER_RAW, true) => $snake.'_',
            in_array($snake, self::KEYWORDS, true) => 'r#'.$snake,
            default => $snake,
        };
    }

    /** An identifier cannot be empty and cannot begin with a digit. */
    private static function spelled(string $identifier, string $name, ?string $where): string
    {
        if ($identifier === '') {
            throw new Unemittable(UnemittableReason::EmptyName, $where, "The name [{$name}] has no ASCII letter or digit to make a Rust identifier from.");
        }

        return ctype_digit($identifier[0]) ? '_'.$identifier : $identifier;
    }
}
