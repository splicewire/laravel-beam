<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\MapValues;
use Schemastud\DataSchemas\Attributes\Title;
use Splicewire\Beam\Config\Attributes\ConfigKey;
use Splicewire\Beam\Config\Attributes\ConfigOpaque;
use Splicewire\Beam\Config\Attributes\ConfigRoot;
use Splicewire\Beam\Config\ConfigSection;

/**
 * `beam.core` as a Config Section (ADR-0245; config-sections ticket 13): the beam substrate's models, tables, wire
 * shape, schema store, realms, discovery and doctor settings. Every key is deploy-only and not overridable, as
 * generated: each changes boot, routes or storage, so a publish at runtime could not take effect safely.
 */
#[ConfigRoot(root: 'beam.core', title: 'Core', description: 'The beam substrate: models, tables, response shape, schema store, realms and resource discovery.')]
class BeamCoreSection extends ConfigSection
{
    /**
     * @phpstan-param  array<string, array<string, mixed>>  $realm_gates
     */
    public function __construct(
        #[Title('API root'), Description('The URL root the beam-core package mounts its API under.'), ConfigKey]
        public string $api_root,
        #[Title('Models'), Description('The model classes beam uses, for a host that extends them.'), ConfigKey]
        public BeamCoreModelsConfig $models,
        #[Title('Table names'), Description('The names of beam\'s tables, for reference. Each table is named by the table prefix plus its base name.'), ConfigKey]
        public BeamCoreTablesConfig $tables,
        #[Title('Public intake'), Description('The optional endpoint that accepts anonymous submissions to listed schemas. Off by default.'), ConfigKey]
        public BeamCoreIntakeConfig $intake,
        #[Title('HTTP responses'), Description('The shape of the responses beam\'s resource endpoints return.'), ConfigKey]
        public BeamCoreHttpConfig $http,
        #[Title('Table prefix'), Description('The prefix on every beam table name, beam_ by default. A host adding beam to an existing app can change it so beam\'s tables do not collide with its own.'), ConfigKey]
        public string $table_prefix,
        #[Title('Schema store'), Description('Where schema definitions are read from and written to.'), ConfigKey]
        public BeamCoreSchemaConfig $schema,
        #[Title('Tenancy mode'), Description('single for one database, or multi for tenant-scoped data, as chosen at install. It records intent; the host still wires its own tenancy.'), ConfigKey]
        public string $tenancy,
        #[Title('Realms'), Description('The realm marker classes registered at boot (classes), plus a profile for any realm, keyed by realm name, such as operator or exec: label, home (a route name), surface (site or app) and gate (entitlement, mode hard or soft, optional upsell). A profile declares only what differs from the kit defaults, and a gate counts only when it names an entitlement. Packages contribute profiles too: beam-exec adds exec.'), ConfigKey, ConfigOpaque('Realm classes plus named realm profiles keyed by realm name (label, home, surface site or app, gate with entitlement, mode and upsell), contributed by the host and by packages; a fixed key beside a typed map is not yet expressible (ticket 13 follow-on).')]
        public BeamCoreRealmsConfig $realms,
        #[Title('Realm gates'), Description('Entitlements that hide or lock a realm, keyed by realm, each an entitlement, a mode and an optional upsell. Hard hides the realm from someone without the entitlement; soft shows it locked with the upsell. A realm profile gate that names an entitlement wins. Empty: no realm is gated.'), ConfigKey, MapValues(BeamCoreRealmGateConfig::class)]
        public array $realm_gates,
        #[Title('Host sides'), Description('Which cross-instance sides this host serves.'), ConfigKey]
        public BeamCoreIaConfig $ia,
        #[Title('Entitlements'), Description('Feature keys beam registers as gate abilities.'), ConfigKey]
        public BeamCoreEntitlementsConfig $entitlements,
        #[Title('Resource discovery'), Description('Classes and paths beam reads resource and operation declarations from at boot.'), ConfigKey]
        public BeamCoreParticleConfig $particle,
        #[Title('Discovery listing'), Description('The per-mount listing of the resources a caller can reach.'), ConfigKey]
        public BeamCoreDiscoveryConfig $discovery,
        #[Title('Event catalog'), Description('Classes and paths beam reads publishable event declarations from at boot.'), ConfigKey]
        public BeamCoreEventsConfig $events,
        #[Title('Registry conformance'), Description('Where the registry-conformance check keeps its committed artifact and finds the issue tracker.'), ConfigKey]
        public BeamCoreRegistryConformanceConfig $registry_conformance,
        #[Title('Tailwind scan'), Description('Where the doctor\'s Tailwind source and token checks look.'), ConfigKey]
        public BeamCoreTailwindConfig $tailwind,
        #[Title('Resource realms'), Description('Extra realm membership for resources.'), ConfigKey]
        public BeamCoreResourcesConfig $resources,
        #[Title('Marketing copy'), Description('Where this host\'s marketing copy lives, for the doctor\'s sample-claim check. Empty: that check reads inconclusive.'), ConfigKey]
        public BeamCoreMarketingCopyConfig $marketing_copy,
        #[Title('Model coverage audit'), Description('Settings for the doctor checks beam-core runs over this host\'s code.'), ConfigKey]
        public BeamCoreSurgeonConfig $surgeon,
        #[Title('Config overrides'), Description('How published config overrides reach running processes, and who may edit a workspace\'s own overrides.'), ConfigKey]
        public BeamCoreConfigOverridesConfig $config_overrides,
        #[Title('Install'), Description('What splicewire:beam:install publishes, and where the install check probes.'), ConfigKey]
        public BeamCoreInstallConfig $install,
        #[Title('Graph limits'), Description('The limits on graph read operations. A request beyond a limit is refused, not trimmed.'), ConfigKey]
        public BeamCoreGraphConfig $graph,
        #[Title('Screenshot record host'), Description('Whether this host is the one designated to write browser screenshot baselines. Every other host only reports the drift it sees.'), ConfigKey(env: 'BEAM_CORE_SCREENSHOT_RECORD_HOST')]
        public bool $screenshot_record_host,
    ) {}
}
