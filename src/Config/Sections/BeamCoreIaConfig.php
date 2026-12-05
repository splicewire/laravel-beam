<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.core /ia` ({@see BeamCoreSection}).
 */
class BeamCoreIaConfig extends Data
{
    public function __construct(
        #[Title('Sides served'), Description('hub for a host that operates other instances, client for one that connects to a hub, or neither. Unset: every side.'), ConfigKey]
        public mixed $plays,
    ) {}
}
