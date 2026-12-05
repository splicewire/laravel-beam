<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.core /models` ({@see BeamCoreSection}).
 */
class BeamCoreModelsConfig extends Data
{
    public function __construct(
        #[Title('Particle model'), Description('The particle model class. A host that extends it names its subclass here.'), ConfigKey]
        public string $particle,
    ) {}
}
