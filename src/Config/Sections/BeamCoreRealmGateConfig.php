<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\MapValues;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;
use Splicewire\Beam\Config\Attributes\ConfigKey;
use Splicewire\Beam\Config\Attributes\ConfigOpaque;

/**
 * One `beam.core /realm_gates` entry ({@see BeamCoreSection}), read through {@see \Splicewire\Beam\Ia\RealmProfiles::gate()}.
 * `upsell` is opaque: the projector passes it to the launcher as it is, so its keys are the launcher's to define.
 * `mode` and `upsell` may be left out (Optional, so the schema does not require them): readers take a missing mode as
 * hard and a missing upsell as none (RealmGateCoverageAudit, HostIa).
 */
class BeamCoreRealmGateConfig extends Data
{
    /**
     * @phpstan-param  array<array-key, mixed>|Optional|null  $upsell
     */
    public function __construct(
        #[Title('Entitlement'), Description('The entitlement a principal needs to enter the realm.'), ConfigKey]
        public string $entitlement,
        #[Title('Mode'), Description('hard hides the realm from someone without the entitlement; soft shows it locked with the upsell. Unset: hard.'), ConfigKey]
        public string|Optional|null $mode,
        #[Title('Upsell'), Description('What a soft-gated realm shows when locked, such as a title and a call to action, passed to the launcher as it is.'), ConfigKey, ConfigOpaque('Its fields are open: the launcher defines them, such as title, cta, href or plan, and beam passes them on as they are, translating only the string fields that are copy, so there is no fixed shape to declare.'), MapValues]
        public array|Optional|null $upsell,
    ) {}
}
