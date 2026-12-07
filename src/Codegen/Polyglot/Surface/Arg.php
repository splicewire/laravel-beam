<?php

namespace Splicewire\Beam\Codegen\Polyglot\Surface;

/**
 * One argument of a request.
 *
 * `name` is the name a PHP caller writes on the request's primary method. `wire` is the exact wire key: the path
 * placeholder, the query key, the family's prefix, or the body member; a collapsed body has none and `wire` is empty.
 * `type` never has an outer `optional`: `required` says whether the caller may leave the argument out, and `unset` is
 * the JSON value the PHP client sends when they do (contract section 4). `facets` lists the bracketed keys the spec
 * declares for a query family.
 */
final readonly class Arg
{
    /**
     * @param  list<string>  $facets
     */
    public function __construct(
        public string $name,
        public string $wire,
        public SurfaceType $type,
        public bool $required,
        public mixed $unset,
        public ArgLocation $location,
        public ?string $doc = null,
        public array $facets = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'wire' => $this->wire,
            'type' => $this->type->toArray(),
            'required' => $this->required,
            'unset' => $this->unset,
            'location' => $this->location->value,
        ]
            + ($this->facets === [] ? [] : ['facets' => $this->facets])
            + ($this->doc === null ? [] : ['doc' => $this->doc]);
    }
}
