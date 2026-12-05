<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.core /registry_conformance` ({@see BeamCoreSection}).
 */
class BeamCoreRegistryConformanceConfig extends Data
{
    public function __construct(
        #[Title('Artifact path'), Description('Where the registry-conformance command writes and checks its committed artifact.'), ConfigKey(env: 'BEAM_REGISTRY_CONFORMANCE_ARTIFACT')]
        public ?string $artifact,
        #[Title('Issue tracker path'), Description('The root of the issue tracker on this machine, used to check that a deferred entry\'s ticket is still open. Unset: those entries are reported unverified.'), ConfigKey(env: 'BEAM_TRACKER_PATH')]
        public ?string $tracker_path,
    ) {}
}
