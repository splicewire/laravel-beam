<?php

namespace Splicewire\Beam\Codegen\Polyglot\Surface;

/** An enum the clients emit. `backing` is `string` or `int`; `cases` are the wire values in spec order. */
final readonly class EnumType
{
    /**
     * @param  list<int|string>  $cases
     */
    public function __construct(
        public string $name,
        public string $source,
        public string $backing,
        public array $cases,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'source' => $this->source, 'backing' => $this->backing, 'cases' => $this->cases];
    }
}
