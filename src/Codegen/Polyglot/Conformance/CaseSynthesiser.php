<?php

namespace Splicewire\Beam\Codegen\Polyglot\Conformance;

use InvalidArgumentException;
use Splicewire\Beam\Codegen\Polyglot\Surface\Arg;
use Splicewire\Beam\Codegen\Polyglot\Surface\ArgLocation;
use Splicewire\Beam\Codegen\Polyglot\Surface\Method;
use Splicewire\Beam\Codegen\Polyglot\Surface\RecordType;
use Splicewire\Beam\Codegen\Polyglot\Surface\Service;
use Splicewire\Beam\Codegen\Polyglot\Surface\Surface;
use Splicewire\Beam\Codegen\Polyglot\Surface\SurfaceType;
use Splicewire\Beam\Codegen\Polyglot\Surface\TypeKind;

/**
 * Writes the cases of the wire corpus from a surface (contract section 9).
 *
 * Every value is made up from the argument's name and type alone, so the same surface gives the same cases on every
 * run and on every machine: nothing is random, and nothing is read from the clock or the environment.
 *
 * - A method has a `minimal` case holding its required arguments, and a `full` case holding every argument when that
 *   differs. An argument the method fixes is in neither.
 * - The first method of each domain that has cases has its minimal case twice more, as a guest client and as a
 *   client with no token.
 * - A method a value cannot be made up for has no case, and is listed with its {@see UncasedReason}.
 *
 * The values keep clear of the places the PHP client and the contract are known to part: a path argument holds
 * unreserved characters only, and a record, a map and an untyped object are never empty (PHP holds all three as an
 * array, and sends an empty one as `[]`).
 */
final class CaseSynthesiser
{
    /** What a path argument's value may hold: RFC 3986's unreserved characters, which no client encodes. */
    private const UNRESERVED = '/^[A-Za-z0-9._~-]+$/D';

    /** @var array<string, RecordType> */
    private array $records = [];

    public function __construct(private readonly Surface $surface)
    {
        foreach ($surface->types as $type) {
            $this->records[$type->name] = $type;
        }
    }

    /**
     * One set per service, in the surface's order. A service none of whose methods has a case still has a set.
     *
     * @return list<CaseSet>
     */
    public function sets(): array
    {
        return array_map(fn (Service $service): CaseSet => $this->service($service), $this->surface->services);
    }

    public function service(Service $service): CaseSet
    {
        $cases = [];
        $uncased = [];
        $first = true;

        foreach ($service->methods as $method) {
            try {
                $minimal = $this->arguments($method, false);
                $full = $this->arguments($method, true);
            } catch (Unsynthesisable $unsynthesisable) {
                $uncased[] = new Uncased($service->domain, $method->name, $unsynthesisable->reason, $unsynthesisable->getMessage());

                continue;
            }

            $case = fn (CaseKind $kind, array $arguments): WireCase => new WireCase(
                $service->domain,
                $method->name,
                $kind,
                $method->request->key,
                $arguments,
                $method->request->body->fileArg,
            );

            $cases[] = $case(CaseKind::Minimal, $minimal);

            if ($full !== $minimal) {
                $cases[] = $case(CaseKind::Full, $full);
            }

            if ($first) {
                $cases[] = $case(CaseKind::Guest, $minimal);
                $cases[] = $case(CaseKind::Anonymous, $minimal);
                $first = false;
            }
        }

        return new CaseSet($service->domain, $cases, $uncased);
    }

    /**
     * The method's free arguments by name, in the request's order: path, body, query.
     *
     * @return array<string, mixed>
     */
    private function arguments(Method $method, bool $full): array
    {
        $arguments = [];

        foreach ($method->request->args() as $arg) {
            if (array_key_exists($arg->name, $method->binds) || (! $arg->required && ! $full)) {
                continue;
            }

            $arguments[$arg->name] = $this->argument($arg, $method->request->body->fileArg, $full);
        }

        return $arguments;
    }

    private function argument(Arg $arg, ?string $fileArg, bool $full): mixed
    {
        $type = $arg->type->required();

        if ($arg->location === ArgLocation::Path) {
            return $this->segment($arg, $type);
        }

        if ($type->kind === TypeKind::File) {
            if ($arg->name !== $fileArg) {
                throw new Unsynthesisable(UncasedReason::TypeHasNoValue, "the argument {$arg->name} is a file and is not the request's file part");
            }

            $slug = self::slug($arg->name);

            return ['filename' => "{$slug}-1.txt", 'content' => "{$slug}-1-contents"];
        }

        if ($type->kind === TypeKind::MapOf && $arg->facets !== []) {
            return $this->map($type, array_slice($arg->facets, 0, 2), $full, []);
        }

        return $this->value($type, $arg->name, 1, $full, []);
    }

    /** A path argument's value: one the client sends as it stands. */
    private function segment(Arg $arg, SurfaceType $type): string|int
    {
        if ($type->kind === TypeKind::Enum) {
            $cases = $this->cases($type);
            $from = crc32($arg->name);

            for ($at = 0; $at < count($cases); $at++) {
                $case = $cases[($from + $at) % count($cases)];

                if (is_int($case) || (preg_match(self::UNRESERVED, $case) === 1 && $case !== '.' && $case !== '..')) {
                    return $case;
                }
            }

            throw new Unsynthesisable(UncasedReason::PathValueReserved, "every case of {$type->name}, the path argument {$arg->name}, holds a reserved character");
        }

        if (! in_array($type->kind, [TypeKind::String, TypeKind::Uuid, TypeKind::Int], true)) {
            throw new Unsynthesisable(UncasedReason::PathArgumentType, "the path argument {$arg->name} is {$type->describe()}");
        }

        /** @var string|int */
        return $this->value($type, $arg->name, 1, false, []);
    }

    /**
     * @param  list<string>  $within  the records being written, outermost first
     */
    private function value(SurfaceType $type, string $name, int $ordinal, bool $full, array $within): mixed
    {
        $slug = self::slug($name);
        $seed = crc32($name) + $ordinal - 1;

        return match ($type->kind) {
            TypeKind::Optional => $this->value($this->inner($type), $name, $ordinal, $full, $within),
            TypeKind::String => "{$slug}-{$ordinal}",
            TypeKind::Uuid => self::uuid("{$name}#{$ordinal}"),
            TypeKind::Int => 10 + $seed % 90,
            TypeKind::Float => 10 + $seed % 90 + 0.5,
            TypeKind::Bool => $seed % 2 === 0,
            TypeKind::Timestamp => '2026-01-02T03:04:05Z',
            TypeKind::Json => [$slug => "{$slug}-{$ordinal}"],
            TypeKind::ListOf => $this->inner($type)->kind === TypeKind::Json
                ? ["{$slug}-1", 2]
                : [$this->value($this->inner($type), $name, 1, $full, $within), $this->value($this->inner($type), $name, 2, $full, $within)],
            TypeKind::MapOf => $this->map($type, ["{$slug}-key-1", "{$slug}-key-2"], $full, $within),
            TypeKind::Record => $this->record($type, $ordinal, $full, $within),
            TypeKind::Enum => $this->cases($type)[$seed % count($this->cases($type))],
            TypeKind::Bytes, TypeKind::File => throw new Unsynthesisable(UncasedReason::TypeHasNoValue, "{$name} holds {$type->describe()}"),
        };
    }

    /**
     * A map with these keys. Each value is named after its key.
     *
     * @param  list<string>  $keys
     * @param  list<string>  $within
     * @return array<string, mixed>
     */
    private function map(SurfaceType $type, array $keys, bool $full, array $within): array
    {
        $map = [];

        foreach ($keys as $key) {
            $map[$key] = $this->value($this->inner($type), $key, 1, $full, $within);
        }

        return $map;
    }

    /**
     * A record by wire key: its required fields, and its optional ones too in a full case. A field that would hold a
     * record already being written is left out, and a record that would be empty has its first field set.
     *
     * @param  list<string>  $within
     * @return array<string, mixed>
     */
    private function record(SurfaceType $type, int $ordinal, bool $full, array $within): array
    {
        $name = (string) $type->name;
        $record = $this->records[$name] ?? throw new InvalidArgumentException("The surface names the record [{$name}] and does not hold it.");

        if (in_array($name, $within, true)) {
            throw new Unsynthesisable(UncasedReason::RequiredCycle, "the record {$name} holds itself through required fields");
        }

        $within[] = $name;
        $fields = [];
        $spare = [];

        foreach ($record->fields as $field) {
            if ($field->type->kind !== TypeKind::Optional) {
                $fields[$field->name] = $this->value($field->type, $field->name, $ordinal, $full, $within);

                continue;
            }

            try {
                $value = $this->value($field->type, $field->name, $ordinal, $full, $within);
            } catch (Unsynthesisable $unsynthesisable) {
                if ($unsynthesisable->reason !== UncasedReason::RequiredCycle) {
                    throw $unsynthesisable;
                }

                continue;
            }

            if ($full) {
                $fields[$field->name] = $value;
            } elseif ($spare === []) {
                $spare = [$field->name => $value];
            }
        }

        if ($fields === [] && $spare === []) {
            throw new Unsynthesisable(UncasedReason::EmptyRecord, "the record {$name} has no field that can be set");
        }

        return $fields === [] ? $spare : $fields;
    }

    /**
     * @return non-empty-list<string|int>
     */
    private function cases(SurfaceType $type): array
    {
        $name = (string) $type->name;
        $enum = $this->surface->enum($name) ?? throw new InvalidArgumentException("The surface names the enum [{$name}] and does not hold it.");
        $cases = $enum->cases;

        if ($cases === []) {
            throw new InvalidArgumentException("The enum [{$name}] has no case.");
        }

        return $cases;
    }

    private function inner(SurfaceType $type): SurfaceType
    {
        return $type->inner ?? throw new InvalidArgumentException("A {$type->kind->value} type holds no inner type.");
    }

    /** The name in lower case with `-` between its words: `perPage` and `per_page` are both `per-page`. */
    private static function slug(string $name): string
    {
        $words = (string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '-', $name);

        return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($words)), '-');
    }

    /** A UUID whose digits are the hash of the name. Its version and variant digits are those of a random UUID. */
    private static function uuid(string $name): string
    {
        $hash = md5($name);

        return sprintf(
            '%s-%s-4%s-8%s-%s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            substr($hash, 13, 3),
            substr($hash, 17, 3),
            substr($hash, 20, 12),
        );
    }
}
