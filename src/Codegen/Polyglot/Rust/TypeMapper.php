<?php

namespace Splicewire\Beam\Codegen\Polyglot\Rust;

use Splicewire\Beam\Codegen\Polyglot\Surface\SurfaceType;
use Splicewire\Beam\Codegen\Polyglot\Surface\TypeKind;

/**
 * The Rust type for a type of the surface, as one generated file writes it.
 *
 * One mapper serves one file. It is told how that file reaches a record (by its bare name inside `types.rs`, through
 * `types::` from a domain's module) and it remembers whether the file named a record or an enum, so the file imports
 * `types` and `enums` only when it uses them: an unused import is a warning, and the proof denies warnings.
 */
final class TypeMapper
{
    private bool $types = false;

    private bool $enums = false;

    /**
     * @param  string  $records  what a record's name follows in this file: `''` or `'types::'`
     */
    public function __construct(private readonly string $records) {}

    /** The path of a record in this file. */
    public function record(string $name, ?string $where = null): string
    {
        $this->types = true;

        return $this->records.Names::type($name, $where);
    }

    /** The path of an enum in this file. */
    public function enum(string $name, ?string $where = null): string
    {
        $this->enums = true;

        return 'enums::'.Names::type($name, $where);
    }

    /**
     * @param  string|null  $where  what holds the type, for a refusal's message
     */
    public function text(SurfaceType $type, ?string $where = null): TypeText
    {
        return match ($type->kind) {
            TypeKind::String, TypeKind::Uuid, TypeKind::Timestamp => TypeText::of('String'),
            TypeKind::Int => TypeText::of('i64'),
            TypeKind::Float => TypeText::of('f64'),
            TypeKind::Bool => TypeText::of('bool'),
            TypeKind::Json => TypeText::of('serde_json::Value'),
            TypeKind::ListOf => TypeText::of('Vec', $this->inner($type, $where)),
            TypeKind::MapOf => TypeText::of('std::collections::BTreeMap', TypeText::of('String'), $this->inner($type, $where)),
            TypeKind::Optional => TypeText::of('Option', $this->inner($type, $where)),
            TypeKind::Record => $type->boxed
                ? TypeText::of('Box', TypeText::of($this->record((string) $type->name, $where)))
                : TypeText::of($this->record((string) $type->name, $where)),
            TypeKind::Enum => TypeText::of($this->enum((string) $type->name, $where)),
            TypeKind::Bytes, TypeKind::File => throw new Unemittable(
                UnemittableReason::TypeHasNoRustForm,
                $where,
                "The type [{$type->kind->value}] has a Rust form only as the file of an upload.",
            ),
        };
    }

    public function usesTypes(): bool
    {
        return $this->types;
    }

    public function usesEnums(): bool
    {
        return $this->enums;
    }

    private function inner(SurfaceType $type, ?string $where): TypeText
    {
        if ($type->inner === null) {
            throw new Unemittable(UnemittableReason::TypeHasNoRustForm, $where, "The type [{$type->kind->value}] does not say what it holds.");
        }

        return $this->text($type->inner, $where);
    }
}
