<?php

namespace Splicewire\Beam\Codegen\Polyglot\Surface;

/**
 * One method of a service. A request has one primary method and one more for each `variants` entry of its hint.
 * `binds` maps an argument name to the constant this method always sends for it.
 */
final readonly class Method
{
    /**
     * @param  array<string, bool|float|int|string|null>  $binds
     * @param  list<Refusal>  $refusals
     */
    public function __construct(
        public string $name,
        public Request $request,
        public array $binds,
        public Returns $returns,
        public array $refusals,
        public string $doc,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'request' => $this->request->key,
            'binds' => (object) $this->binds,
            'returns' => $this->returns->toArray(),
            'refusals' => array_map(fn (Refusal $refusal): array => $refusal->toArray(), $this->refusals),
            'doc' => $this->doc,
        ];
    }
}
