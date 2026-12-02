<?php

namespace Splicewire\Beam\Collections;

use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;
use Splicewire\Beam\Write\Contracts\MapsToModelAttributes;

#[Title('Collection fields')]
#[TypeScript]
class CollectionInputData extends Data implements MapsToModelAttributes
{
    /** @param array<string, mixed> $fields */
    public function __construct(public array $fields) {}

    /**
     * The collection's own fields are the columns: the collection backing writes them as the record's payload.
     *
     * @return array<string, mixed>
     */
    public function toModelAttributes(): array
    {
        return $this->fields;
    }
}
