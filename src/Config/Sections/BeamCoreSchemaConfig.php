<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\ArrayItems;
use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.core /schema` ({@see BeamCoreSection}).
 */
class BeamCoreSchemaConfig extends Data
{
    /**
     * @phpstan-param  list<string>  $sources
     */
    public function __construct(
        #[Title('Read order'), Description('The stores schemas are read from, first match wins: fleet, db, file.'), ConfigKey, ArrayItems('string')]
        public array $sources,
        #[Title('Write store'), Description('The store a runtime schema registration is written to. db keeps each tenant\'s registrations in its own data.'), ConfigKey]
        public string $write_source,
        #[Title('Fleet directory'), Description('The committed directory the fleet store reads, relative to resources unless absolute.'), ConfigKey]
        public string $fleet_path,
    ) {}
}
