<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.core /entitlements` ({@see BeamCoreSection}).
 */
class BeamCoreEntitlementsConfig extends Data
{
    /**
     * @phpstan-param  list<string>  $keys
     */
    public function __construct(
        #[Title('Extra feature keys'), Description('Feature keys to register beyond those in the app\'s entitlements.'), ConfigKey]
        public array $keys,
    ) {}
}
