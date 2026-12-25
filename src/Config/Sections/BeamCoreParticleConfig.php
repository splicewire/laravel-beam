<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\ArrayItems;
use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.core /particle` ({@see BeamCoreSection}).
 */
class BeamCoreParticleConfig extends Data
{
    /**
     * @phpstan-param  list<string>  $classes
     * @phpstan-param  list<string>  $discover_paths
     */
    public function __construct(
        #[Title('Classes'), Description('Resource and operation classes registered at boot.'), ConfigKey, ArrayItems('string')]
        public array $classes,
        #[Title('Scanned paths'), Description('Directories scanned on every boot for resource and operation classes. Slower than listing classes.'), ConfigKey, ArrayItems('string')]
        public array $discover_paths,
    ) {}
}
