<?php

namespace Splicewire\Beam\Codegen\Polyglot\Rust;

/**
 * Where `rustfmt` breaks a line, for the shapes the Rust emitter writes.
 *
 * The emitter's bytes are committed as they are and no formatter runs on them, so each shape is laid out here the way
 * `rustfmt` lays it out. The rules were measured on rustfmt 1.9.0 with the 2024 style edition and its default
 * settings; `composer polyglot:rust-layout` sweeps every rule across its boundaries against the installed `rustfmt`.
 *
 * Only measured layouts are written. A shape that would need any other break raises {@see Unlayoutable}, and the
 * emitter turns that into a refusal that names what it was writing.
 *
 * Every method takes the indent in columns and returns whole lines without a line ending.
 */
final class Layout
{
    /** `max_width`. */
    public const int WIDTH = 100;

    /** `fn_call_width`: the widest list of two or more arguments `rustfmt` keeps on the callee's line. */
    public const int ARGUMENTS = 60;

    /** `struct_lit_width`: the widest list of fields `rustfmt` keeps on one line in a struct literal. */
    public const int LITERAL = 18;

    /** `short_array_element_width_threshold`: when no argument is wider, `rustfmt` packs a broken list instead. */
    public const int PACKED = 10;

    /** An argument `rustfmt` packs when it is short: a name, or a borrow of one. */
    private const string NAME = '/^&?(?:r#)?[A-Za-z_][A-Za-z0-9_]*$/D';

    /** A line that has no break: it fits or it is refused. */
    public static function line(int $indent, string $text): string
    {
        return self::checked([self::pad($indent).$text])[0];
    }

    /**
     * A call that is a whole statement: `request.member("name", &input.name)?;`.
     *
     * @param  list<string>  $arguments
     * @return list<string>
     */
    public static function call(int $indent, string $callee, array $arguments, string $tail = ';'): array
    {
        $line = self::pad($indent).$callee.'('.implode(', ', $arguments).')'.$tail;

        if (self::horizontal($arguments) && strlen($line) <= self::limit($callee, $tail)) {
            return [$line];
        }

        // A method call that is too long for its line with arguments that would fit is broken at the dot.
        if (self::horizontal($arguments) && self::method($callee)) {
            throw Unlayoutable::line($line);
        }

        return self::checked([
            self::pad($indent).$callee.'(',
            ...self::vertical($indent + 4, $arguments, $line),
            self::pad($indent).')'.$tail,
        ]);
    }

    /**
     * A call bound to a name: `let request = update_thing(id, input)?;`.
     *
     * @param  list<string>  $arguments
     * @return list<string>
     */
    public static function let(int $indent, string $binding, string $callee, array $arguments, string $tail = ';'): array
    {
        $call = $callee.'('.implode(', ', $arguments).')'.$tail;
        $line = self::pad($indent).'let '.$binding.' = '.$call;

        if (! self::horizontal($arguments)) {
            return self::checked([
                self::pad($indent).'let '.$binding.' = '.$callee.'(',
                ...self::vertical($indent + 4, $arguments, $line),
                self::pad($indent).')'.$tail,
            ]);
        }

        if (strlen($line) <= self::limit($callee, $tail)) {
            return [$line];
        }

        if (self::method($callee) || ! self::fits(self::pad($indent + 4).$call)) {
            throw Unlayoutable::line($line);
        }

        return [self::pad($indent).'let '.$binding.' =', self::pad($indent + 4).$call];
    }

    /**
     * A function's signature up to and including its opening brace.
     *
     * @param  list<string>  $parameters
     * @return list<string>
     */
    public static function signature(int $indent, string $head, array $parameters, string $returns): array
    {
        $line = self::pad($indent).$head.'('.implode(', ', $parameters).') -> '.$returns.' {';

        if (self::fits($line)) {
            return [$line];
        }

        if ($parameters === []) {
            return self::checked([self::pad($indent).$head.'() -> '.$returns, self::pad($indent).'{']);
        }

        $close = self::pad($indent).') -> '.$returns;

        return self::checked([
            self::pad($indent).$head.'(',
            ...self::each($indent + 4, $parameters),
            // The closing line gives up its brace earlier the deeper it is indented.
            ...(strlen($close.' {') + $indent <= self::WIDTH ? [$close.' {'] : [$close, self::pad($indent).'{']),
        ]);
    }

    /**
     * A named field of a struct: `pub name: Option<String>,`.
     *
     * @return list<string>
     */
    public static function field(int $indent, string $name, TypeText $type): array
    {
        $line = self::pad($indent).$name.': '.$type->inline().',';

        if (self::fits($line)) {
            return [$line];
        }

        if (self::fits(self::pad($indent + 4).$type->inline().',')) {
            return self::checked([self::pad($indent).$name.':', self::pad($indent + 4).$type->inline().',']);
        }

        return self::checked(self::broken($indent, $name.': ', $type));
    }

    /**
     * An attribute with one argument: `#[serde(rename = "wire")]`.
     *
     * @return list<string>
     */
    public static function attribute(int $indent, string $name, string $argument): array
    {
        $line = self::pad($indent).'#['.$name.'('.$argument.')]';

        // One column short of the width: an attribute that would end on the last column is broken.
        if (strlen($line) < self::WIDTH) {
            return [$line];
        }

        return self::checked([
            self::pad($indent).'#['.$name.'(',
            self::pad($indent + 4).$argument,
            self::pad($indent).')]',
        ]);
    }

    /**
     * One arm of a `match`: `Self::Draft => "draft",`.
     *
     * @return list<string>
     */
    public static function arm(int $indent, string $pattern, string $value): array
    {
        $line = self::pad($indent).$pattern.' => '.$value.',';

        if (self::fits($line)) {
            return [$line];
        }

        return self::checked([
            self::pad($indent).$pattern.' => {',
            self::pad($indent + 4).$value,
            self::pad($indent).'}',
        ]);
    }

    /**
     * A struct literal that is the value of its block: `Self { name, slug: None }`.
     *
     * @param  list<string>  $fields
     * @return list<string>
     */
    public static function literal(int $indent, string $type, array $fields): array
    {
        $inside = implode(', ', $fields);
        $line = self::pad($indent).$type.' { '.$inside.' }';

        if (self::fits($line) && strlen($inside) <= self::LITERAL) {
            return [$line];
        }

        return self::checked([
            self::pad($indent).$type.' {',
            ...self::each($indent + 4, $fields),
            self::pad($indent).'}',
        ]);
    }

    /**
     * A struct literal bound to a name: `let input = api::things::CreateThingInput { name: given.required("name")? };`.
     *
     * A field's line gives up two columns. A method call that ends in `?` is broken at its dot from there, and every
     * other value is held to the same width so that a field is one rule. Narrow fields never get lines of their own:
     * when their one line does not fit, `rustfmt` moves the whole literal below the `=`, which is refused.
     *
     * @param  list<string>  $fields
     * @return list<string>
     */
    public static function bound(int $indent, string $binding, string $type, array $fields): array
    {
        $inside = implode(', ', $fields);
        $open = self::pad($indent).'let '.$binding.' = '.$type.' {';
        $line = $open.' '.$inside.' };';

        if (strlen($inside) <= self::LITERAL) {
            return self::checked([$line]);
        }

        // One column short of the width: an opening line that would end on the last column moves below its `=`.
        if (strlen($open) >= self::WIDTH) {
            throw Unlayoutable::line($open);
        }

        $lines = self::each($indent + 4, $fields);

        foreach ($lines as $field) {
            if (strlen($field) > self::WIDTH - 2) {
                throw Unlayoutable::line($field);
            }
        }

        return [$open, ...$lines, self::pad($indent).'};'];
    }

    /**
     * The opening line of an `impl` of a trait: `impl<'de> serde::Deserialize<'de> for Name {`.
     *
     * @return list<string>
     */
    public static function implementation(int $indent, string $trait, string $type): array
    {
        $line = self::pad($indent).'impl'.$trait.' for '.$type.' {';

        if (self::fits($line)) {
            return [$line];
        }

        return self::checked([
            self::pad($indent).'impl'.$trait,
            self::pad($indent + 4).'for '.$type,
            self::pad($indent).'{',
        ]);
    }

    /**
     * Module names in the order `rustfmt` puts their `mod` lines: byte order, a raw identifier by its bare name.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    public static function modules(array $names): array
    {
        usort($names, static fn (string $a, string $b): int => strcmp(self::bare($a), self::bare($b)));

        return $names;
    }

    public static function pad(int $indent): string
    {
        return str_repeat(' ', $indent);
    }

    /**
     * A type that does not fit after its field's name, broken at its generic arguments.
     *
     * @return list<string>
     */
    private static function broken(int $indent, string $before, TypeText $type): array
    {
        $line = self::pad($indent).$before.$type->inline().',';

        if (self::fits($line)) {
            return [$line];
        }

        if ($type->arguments === []) {
            throw Unlayoutable::line($line);
        }

        $lines = [self::pad($indent).$before.$type->head.'<'];

        foreach ($type->arguments as $argument) {
            array_push($lines, ...self::broken($indent + 4, '', $argument));
        }

        $lines[] = self::pad($indent).'>,';

        return $lines;
    }

    /**
     * One argument to a line, or all of them packed on one.
     *
     * When no argument is wider than {@see self::PACKED}, `rustfmt` fills lines with them instead of giving each its
     * own. That is written for the one list it is measured for: names and borrows of names that fit one line. A
     * second packed line, and a short argument that is anything else, are refused.
     *
     * @param  list<string>  $arguments
     * @return list<string>
     */
    private static function vertical(int $indent, array $arguments, string $line): array
    {
        if ($arguments === []) {
            throw Unlayoutable::line($line);
        }

        if (max(array_map(strlen(...), $arguments)) > self::PACKED) {
            return self::each($indent, $arguments);
        }

        $packed = self::pad($indent).implode(', ', $arguments).',';

        if (! self::fits($packed) || array_filter($arguments, static fn (string $argument): bool => preg_match(self::NAME, $argument) !== 1) !== []) {
            throw Unlayoutable::line($line);
        }

        return [$packed];
    }

    /** The widest line a call may fill: a method call that ends in `?` gives up two columns. */
    private static function limit(string $callee, string $tail): int
    {
        return self::method($callee) && str_contains($tail, '?') ? self::WIDTH - 2 : self::WIDTH;
    }

    private static function method(string $callee): bool
    {
        return str_contains($callee, '.');
    }

    /**
     * @param  list<string>  $arguments
     */
    private static function horizontal(array $arguments): bool
    {
        return count($arguments) < 2 || strlen(implode(', ', $arguments)) <= self::ARGUMENTS;
    }

    /**
     * @param  list<string>  $items
     * @return list<string>
     */
    private static function each(int $indent, array $items): array
    {
        return array_map(static fn (string $item): string => self::pad($indent).$item.',', $items);
    }

    /**
     * @param  list<string>  $lines
     * @return list<string>
     */
    private static function checked(array $lines): array
    {
        foreach ($lines as $line) {
            if (! self::fits($line)) {
                throw Unlayoutable::line($line);
            }
        }

        return $lines;
    }

    private static function fits(string $line): bool
    {
        return strlen($line) <= self::WIDTH;
    }

    private static function bare(string $name): string
    {
        return str_starts_with($name, 'r#') ? substr($name, 2) : $name;
    }
}
