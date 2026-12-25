<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\MapValues;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.core /discovery` ({@see BeamCoreSection}).
 */
class BeamCoreDiscoveryConfig extends Data
{
    /**
     * @phpstan-param  array<string, string>  $probes
     */
    public function __construct(
        #[Title('Enabled'), Description('Mount a discovery listing on each resource mount.'), ConfigKey]
        public bool $enabled,
        #[Title('Middleware probes'), Description('Middleware aliases mapped to the probe class that decides whether a caller passes them. A route behind an alias with no probe is listed as reachable.'), ConfigKey, MapValues('string')]
        public array $probes,
    ) {}
}
