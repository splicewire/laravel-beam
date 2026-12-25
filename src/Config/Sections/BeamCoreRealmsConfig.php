<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\ArrayItems;
use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.core /realms` ({@see BeamCoreSection}). The property holding it is `#[ConfigOpaque]`: beside the fixed `classes`
 * key, `realms` holds a profile per realm, keyed by realm name and read by {@see \Splicewire\Beam\Ia\RealmProfiles}
 * (`{label?, home?, surface?, gate?}`, `classes` reserved). A fixed key beside a typed map is not yet expressible, so
 * this class documents `classes` only; the schema keeps it item-typed and leaves the named profiles open (ticket 13
 * follow-on).
 */
class BeamCoreRealmsConfig extends Data
{
    /**
     * @phpstan-param  list<string>  $classes
     */
    public function __construct(
        #[Title('Realm classes'), Description('Realm marker classes registered at boot. A class can add a realm or replace a built-in one.'), ConfigKey, ArrayItems('string')]
        public array $classes,
    ) {}
}
