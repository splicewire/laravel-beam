<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\ArrayItems;
use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.core /events` ({@see BeamCoreSection}).
 */
class BeamCoreEventsConfig extends Data
{
    /**
     * @phpstan-param  list<string>  $classes
     * @phpstan-param  list<string>  $discover_paths
     */
    public function __construct(
        #[Title('Event classes'), Description('Event classes registered in the catalog at boot.'), ConfigKey, ArrayItems('string')]
        public array $classes,
        #[Title('Scanned paths'), Description('Directories scanned on every boot for event classes.'), ConfigKey, ArrayItems('string')]
        public array $discover_paths,
    ) {}
}
