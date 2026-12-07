<?php

namespace Splicewire\Beam\Codegen\Polyglot\Go;

/**
 * The Go identifier for each name of the surface.
 *
 * A name is read as words: it is split wherever a character is not an ASCII letter or digit, before a capital that
 * follows a small letter or a digit, and before the last capital of a run that a small letter follows. A digit stays
 * with the word before it. The words are joined the way Go names the item: every word capitalised for what a caller
 * reaches (a type, a method, a field, a constant, a builder), and the first word left small for a positional
 * argument. A word of the closed initialism table is written in capitals (`id` is `ID`).
 *
 * Two names can come out equal where the resolver's fold of them differs, because an initialism joins what the fold
 * keeps apart and a mark adds a letter. So whoever writes a name checks it against the names it sits beside. The
 * marks: a name that begins with a digit takes `N` (`n` for a positional argument); a positional argument that is a
 * keyword, a predeclared identifier, a package the file imports or a name a generated function uses for itself takes
 * a trailing underscore; a record's field that would be a method a record can have takes one too.
 */
final class Names
{
    /** The words Go writes in capitals. The list is closed: the contract names it, and a new entry renames things. */
    private const array INITIALISMS = [
        'api' => 'API', 'http' => 'HTTP', 'id' => 'ID', 'json' => 'JSON', 'uri' => 'URI', 'url' => 'URL', 'uuid' => 'UUID',
    ];

    private const array KEYWORDS = [
        'break', 'case', 'chan', 'const', 'continue', 'default', 'defer', 'else', 'fallthrough', 'for', 'func', 'go',
        'goto', 'if', 'import', 'interface', 'map', 'package', 'range', 'return', 'select', 'struct', 'switch', 'type',
        'var',
    ];

    /** The identifiers Go declares for every file. A parameter with one would hide it from the function's own body. */
    private const array PREDECLARED = [
        'any', 'bool', 'byte', 'comparable', 'complex64', 'complex128', 'error', 'float32', 'float64', 'int', 'int8',
        'int16', 'int32', 'int64', 'rune', 'string', 'uint', 'uint8', 'uint16', 'uint32', 'uint64', 'uintptr', 'true',
        'false', 'iota', 'nil', 'append', 'cap', 'clear', 'close', 'complex', 'copy', 'delete', 'imag', 'len', 'make',
        'max', 'min', 'new', 'panic', 'print', 'println', 'real', 'recover',
    ];

    /** The names a generated method or builder declares for itself. */
    private const array LOCALS = ['ctx', 'err', 'found', 'input', 'request', 'response', 's'];

    /** The packages a generated file imports, by the name it calls them. */
    private const array PACKAGES = ['context', 'json', 'runtime'];

    /** The methods a generated record can have. A struct cannot have a field and a method of one name. */
    private const array RECORD_METHODS = ['Error', 'MarshalJSON'];

    /**
     * The methods `go vet` reports on any type unless they have the signature of the standard interface they name.
     * It holds `MarshalXML` and `UnmarshalXML` to one as well, and no name becomes either: `Xml` is how that word is
     * written here.
     */
    private const array VETTED = [
        'GobDecode', 'GobEncode', 'MarshalJSON', 'ReadByte', 'ReadRune', 'UnmarshalJSON', 'UnreadByte', 'UnreadRune',
        'WriteByte',
    ];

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

    /** A type, an enum, a service's field on the client, or a field of an input: `ThingID`. */
    public static function exported(string $name, ?string $where = null): string
    {
        return self::joined([$name], $where);
    }

    /** The type of a domain's service: `ThingsService`. */
    public static function service(string $domain, ?string $where = null): string
    {
        return self::joined([$domain, 'Service'], $where);
    }

    /** The input of a request. A request's name is its own only within its domain, and Go has one package. */
    public static function input(string $domain, string $request, ?string $where = null): string
    {
        return self::joined([$domain, $request, 'Input'], $where);
    }

    /** The function that returns a request unsent. */
    public static function builder(string $domain, string $request, ?string $where = null): string
    {
        return self::joined([$domain, $request, 'Request'], $where);
    }

    /** A method of a service. */
    public static function method(string $name, ?string $where = null): string
    {
        $method = self::exported($name, $where);

        if (in_array($method, self::VETTED, true)) {
            throw new Unemittable(UnemittableReason::ReservedName, $where, "The name [{$name}] would be the Go method [{$method}], which `go vet` holds to the signature of a standard interface.");
        }

        return $method;
    }

    /**
     * A field of a record. The mark does not depend on whether this record has the method, so a field keeps its name
     * when its record becomes a refusal or gains a list.
     */
    public static function field(string $name, ?string $where = null): string
    {
        $field = self::exported($name, $where);

        return in_array($field, self::RECORD_METHODS, true) ? $field.'_' : $field;
    }

    /** A positional argument: `thingID`. */
    public static function positional(string $name, ?string $where = null): string
    {
        $words = self::words($name);

        if ($words === []) {
            throw self::unnamed($name, $where);
        }

        $identifier = array_shift($words).implode('', array_map(self::word(...), $words));

        if (ctype_digit($identifier[0])) {
            $identifier = 'n'.$identifier;
        }

        foreach ([self::KEYWORDS, self::PREDECLARED, self::LOCALS, self::PACKAGES] as $taken) {
            if (in_array($identifier, $taken, true)) {
                return $identifier.'_';
            }
        }

        return $identifier;
    }

    /**
     * The constant of an enum's case: the enum's Go name, then the case. The enum's name is in front, so a case that
     * begins with a digit needs no mark, and a negative number is named for its digits.
     */
    public static function constant(string $enum, int|string $case, ?string $where = null): string
    {
        $words = self::words((string) $case);

        if ($words === []) {
            throw new Unemittable(UnemittableReason::EmptyName, $where, "The case [{$case}] has no ASCII letter or digit to make a Go identifier from.");
        }

        return $enum.implode('', array_map(self::word(...), $words));
    }

    /**
     * The file of a domain's service, in `api/`. The ending keeps it from being a test file, from carrying a build
     * constraint in its name, and from being one of the files every client has.
     */
    public static function file(string $domain, ?string $where = null): string
    {
        $words = self::words($domain);

        if ($words === []) {
            throw self::unnamed($domain, $where);
        }

        return implode('_', $words).'_service.go';
    }

    /**
     * The words of every part, capitalised and joined. A part with no word stops generation: left out, it would give
     * two items one name.
     *
     * @param  list<string>  $parts
     */
    private static function joined(array $parts, ?string $where): string
    {
        $identifier = '';

        foreach ($parts as $part) {
            $words = self::words($part);

            if ($words === []) {
                throw self::unnamed($part, $where);
            }

            $identifier .= implode('', array_map(self::word(...), $words));
        }

        return ctype_digit($identifier[0]) ? 'N'.$identifier : $identifier;
    }

    private static function word(string $word): string
    {
        return self::INITIALISMS[$word] ?? ucfirst($word);
    }

    private static function unnamed(string $name, ?string $where): Unemittable
    {
        return new Unemittable(UnemittableReason::EmptyName, $where, "The name [{$name}] has no ASCII letter or digit to make a Go identifier from.");
    }
}
