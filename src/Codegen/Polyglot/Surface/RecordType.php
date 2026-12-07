<?php

namespace Splicewire\Beam\Codegen\Polyglot\Surface;

/** A record the clients emit. `source` is the spec component it comes from; `name` is the emitted type name. */
final readonly class RecordType
{
    /**
     * @param  list<RecordField>  $fields
     */
    public function __construct(
        public string $name,
        public string $source,
        public array $fields,
        public ?string $doc = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'source' => $this->source,
            'fields' => array_map(fn (RecordField $field): array => $field->toArray(), $this->fields),
        ] + ($this->doc === null ? [] : ['doc' => $this->doc]);
    }
}
