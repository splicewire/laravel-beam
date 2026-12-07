<?php

namespace Splicewire\Beam\Codegen\Polyglot\Surface;

/** One field of an emitted record. `name` is the wire key, exactly as the spec writes it. */
final readonly class RecordField
{
    public function __construct(
        public string $name,
        public SurfaceType $type,
        public ?string $doc = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'type' => $this->type->toArray()] + ($this->doc === null ? [] : ['doc' => $this->doc]);
    }
}
