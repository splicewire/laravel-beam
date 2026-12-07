<?php

namespace Splicewire\Beam\Codegen\Polyglot\Surface;

/**
 * What a method returns for a 2xx response. `type` is the emitted type name of a `record` or a `recordList`. `path`
 * and `required` belong to `json` and `string`: the dotted path the value is taken at (the whole body when null) and
 * the members a value must hold as non-empty strings.
 */
final readonly class Returns
{
    /**
     * @param  list<string>  $required
     */
    public function __construct(
        public ReturnsKind $kind,
        public ?string $type = null,
        public ?string $path = null,
        public array $required = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['kind' => $this->kind->value]
            + ($this->type === null ? [] : ['type' => $this->type])
            + ($this->path === null ? [] : ['path' => $this->path])
            + ($this->required === [] ? [] : ['required' => $this->required]);
    }
}
