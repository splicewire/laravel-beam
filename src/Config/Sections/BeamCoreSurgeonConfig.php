<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.core /surgeon` ({@see BeamCoreSection}).
 */
class BeamCoreSurgeonConfig extends Data
{
    public function __construct(
        #[Title('Model coverage'), Description('The audit that lists models with no resource.'), ConfigKey]
        public BeamCoreSurgeonModelSurfaceCoverageConfig $model_surface_coverage,
    ) {}
}
