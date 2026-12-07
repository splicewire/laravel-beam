<?php

namespace Splicewire\Beam\Codegen\Polyglot\Surface;

/**
 * A type in neutral form: the model's type with references resolved, aliases followed and everything the contract
 * leaves untyped folded to `json`. `inner` is the element of a list, the value of a map or the type an optional wraps.
 * `name` is the emitted type name of a record or an enum. `boxed` is set on the record reference that closes a
 * reference cycle, which Go writes as a pointer and Rust as a `Box`.
 */
final readonly class SurfaceType
{
    public function __construct(
        public TypeKind $kind,
        public ?SurfaceType $inner = null,
        public ?string $name = null,
        public bool $boxed = false,
    ) {}

    public static function of(TypeKind $kind): self
    {
        return new self($kind);
    }

    /** This type with an outer `optional` removed. */
    public function required(): self
    {
        return $this->kind === TypeKind::Optional && $this->inner !== null ? $this->inner : $this;
    }

    /** Whether this type is, or holds at any depth, the given kind. */
    public function holds(TypeKind $kind): bool
    {
        return $this->kind === $kind || ($this->inner !== null && $this->inner->holds($kind));
    }

    /** One line a person can read: `optional<list<record AgentData>>`. */
    public function describe(): string
    {
        $own = $this->name === null ? $this->kind->value : $this->kind->value.' '.$this->name;

        return $this->inner === null ? $own : $own.'<'.$this->inner->describe().'>';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['kind' => $this->kind->value]
            + ($this->name === null ? [] : ['name' => $this->name])
            + ($this->boxed ? ['boxed' => true] : [])
            + ($this->inner === null ? [] : ['inner' => $this->inner->toArray()]);
    }
}
