<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.core /surgeon/model_surface_coverage` ({@see BeamCoreSection}).
 */
class BeamCoreSurgeonModelSurfaceCoverageConfig extends Data
{
    /**
     * @phpstan-param  list<class-string>  $exclude_models
     */
    public function __construct(
        #[Title('Excluded models'), Description('Model classes that deliberately have no resource, such as pivots. The audit stops listing them.'), ConfigKey]
        public array $exclude_models,
    ) {}
}
