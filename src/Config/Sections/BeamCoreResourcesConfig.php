<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\MapValues;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;
use Splicewire\Beam\Config\Attributes\ConfigOpaque;

/**
 * `beam.core /resources` ({@see BeamCoreSection}).
 */
class BeamCoreResourcesConfig extends Data
{
    /**
     * @phpstan-param  array<string, list<string>>  $realm_map
     */
    public function __construct(
        #[Title('Realm membership'), Description('Resource keys added to each realm, on top of the frame realm map: a realm name mapped to a list of resource keys, such as operator => [plans, tenants]. A realm named when a resource is registered wins.'), ConfigKey, ConfigOpaque('Realm name to a list of resource keys; a typed map of lists is not yet expressible (ticket 13 follow-on).'), MapValues('array')]
        public array $realm_map,
    ) {}
}
