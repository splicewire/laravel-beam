<?php

namespace Splicewire\Beam\Tests\Fixtures\Config;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;

/** The nested group of {@see Cs13CopySection}: its one key still carries the generator's stub description. */
class Cs13CopyInner extends Data
{
    public function __construct(
        #[Title('Stubbed'), Description('The `stubbed` setting.')]
        public string $stubbed,
    ) {}
}
