<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\ArrayItems;
use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.core /realms` ({@see BeamCoreSection}).
 */
class BeamCoreRealmsConfig extends Data
{
    public function __construct(
        #[Title('Realm classes'), Description('Realm marker classes registered at boot. A class can add a realm or replace a built-in one.'), ConfigKey, ArrayItems('string')]
        public array $classes,
    ) {}
}
