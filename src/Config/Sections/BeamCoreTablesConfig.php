<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.core /tables` ({@see BeamCoreSection}).
 */
class BeamCoreTablesConfig extends Data
{
    public function __construct(
        #[Title('Particles table'), Description('The particles table name, for reference.'), ConfigKey]
        public string $particles,
    ) {}
}
