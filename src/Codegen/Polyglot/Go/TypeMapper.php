<?php

namespace Splicewire\Beam\Codegen\Polyglot\Go;

use Splicewire\Beam\Codegen\Polyglot\Surface\SurfaceType;
use Splicewire\Beam\Codegen\Polyglot\Surface\TypeKind;

/**
 * A surface type as Go (contract section 5). One mapper writes one file and remembers whether the file named
 * `json.RawMessage`, which decides the file's imports.
 */
final class TypeMapper
{
    private bool $json = false;

    /**
     * @param  bool  $argument  the type is an input's own field, where untyped JSON is whatever the caller passes
     */
    public function text(SurfaceType $type, string $where, bool $argument = false): string
    {
        return match ($type->kind) {
            TypeKind::String, TypeKind::Uuid, TypeKind::Timestamp => 'string',
            TypeKind::Int => 'int64',
            TypeKind::Float => 'float64',
            TypeKind::Bool => 'bool',
            TypeKind::Json => $argument ? 'any' : $this->raw(),
            TypeKind::ListOf => '[]'.$this->text($this->inner($type, $where), $where, $argument),
            TypeKind::MapOf => 'map[string]'.$this->text($this->inner($type, $where), $where, $argument),
            TypeKind::Optional => $this->optional($this->inner($type, $where), $where, $argument),
            TypeKind::Record => ($type->boxed ? '*' : '').$this->record((string) $type->name, $where),
            TypeKind::Enum => $this->enum((string) $type->name, $where),
            TypeKind::Bytes, TypeKind::File => throw new Unemittable(UnemittableReason::TypeHasNoGoForm, $where, "The type [{$type->kind->value}] has a Go form only as the file of an upload."),
        };
    }

    public function record(string $name, string $where): string
    {
        return Names::exported($name, $where);
    }

    public function enum(string $name, string $where): string
    {
        return Names::exported($name, $where);
    }

    /** The type of a decoded value that is left as JSON. */
    public function raw(): string
    {
        $this->json = true;

        return 'json.RawMessage';
    }

    /** Whether Go already has a value of the type that means unset: `nil`. Such a type takes no pointer. */
    public static function nilable(SurfaceType $type): bool
    {
        return match ($type->kind) {
            TypeKind::ListOf, TypeKind::MapOf, TypeKind::Json, TypeKind::Optional => true,
            TypeKind::Record => $type->boxed,
            default => false,
        };
    }

    public function usesJson(): bool
    {
        return $this->json;
    }

    private function optional(SurfaceType $inner, string $where, bool $argument): string
    {
        return (self::nilable($inner) ? '' : '*').$this->text($inner, $where, $argument);
    }

    private function inner(SurfaceType $type, string $where): SurfaceType
    {
        return $type->inner ?? throw new Unemittable(UnemittableReason::TypeHasNoGoForm, $where, "The type [{$type->kind->value}] does not say what it holds.");
    }
}
