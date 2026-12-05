<?php

use Schemastud\DataSchemas\Migration\AcceptanceGate;
use Splicewire\Beam\Config\ConfigSectionCoverage;
use Splicewire\Beam\Config\ConfigSectionRegistry;
use Splicewire\Beam\Config\ConfigSectionSchema;
use Splicewire\Beam\Config\Sections\BeamBrandSection;
use Splicewire\Beam\Config\Sections\BeamClientSection;
use Splicewire\Beam\Config\Sections\BeamCoreSection;
use Splicewire\Beam\Config\Sections\BeamSeedSection;
use Splicewire\Beam\Config\Sections\WebhooksSection;
use Splicewire\Beam\Tests\TestCase;

uses(TestCase::class);

/*
 * config-sections 13 — every config root beam ships is a Config Section (ADR-0245): registered by beam with its package
 * file, every key Host-tier with a Deploy effect, the file naming exactly the declared keys, and the shipped defaults
 * valid against it. beam.localization has its own test (tests/Localization/LocalizationSectionTest.php).
 */

dataset('beam config sections', [
    'beam.core' => ['beam.core', BeamCoreSection::class, 'beam/core', ['table_prefix' => 5]],
    'beam.client' => ['beam.client', BeamClientSection::class, 'beam/client', ['emit_stores' => 'yes']],
    'beam.brand' => ['beam.brand', BeamBrandSection::class, 'beam/brand', ['name' => 5]],
    'beam.seed' => ['beam.seed', BeamSeedSection::class, 'beam/seed', ['scenario' => 5]],
    'webhooks' => ['webhooks', WebhooksSection::class, 'webhooks', ['outbound' => 'every five minutes']],
]);

function beamPackageConfigFile(string $file): string
{
    return __DIR__."/../../config/{$file}.php";
}

it('registers the root with beam as its owner and its package file', function (string $root, string $class, string $file): void {
    $section = app(ConfigSectionRegistry::class)->get($root);

    expect($section)->not->toBeNull()
        ->and($section->section)->toBe($class)
        ->and($section->owner)->toBe('splicewire/laravel-beam')
        ->and(realpath((string) $section->packageFile))->toBe(realpath(beamPackageConfigFile($file)));
})->with('beam config sections');

it('declares every key Host-tier with a Deploy effect, and the config file names exactly those keys', function (string $root, string $class, string $file): void {
    $schema = app(ConfigSectionSchema::class)->for($class);
    $keys = array_keys(require beamPackageConfigFile($file));

    expect(array_keys($schema['properties']))->toEqualCanonicalizing($keys);
    foreach ($schema['properties'] as $key => $property) {
        expect($property[ConfigSectionSchema::KEYWORD]['ceiling'])->toBe('host', $key)
            ->and($property[ConfigSectionSchema::KEYWORD]['effect'])->toBe('deploy', $key);
    }
})->with('beam config sections');

it('accepts the shipped defaults, and refuses a default of the wrong type', function (string $root, string $class, string $file, array $wrong): void {
    $gate = app(AcceptanceGate::class);
    $schema = app(ConfigSectionSchema::class)->for($class);
    $defaults = require beamPackageConfigFile($file);

    expect($gate->accepts($defaults, $schema))->toBeTrue()
        ->and($gate->accepts([...$defaults, ...$wrong], $schema))->toBeFalse();
})->with('beam config sections');

it('merges the package files into config', function (): void {
    expect(config('beam.core.table_prefix'))->toBe('beam_')
        ->and(config('beam.client.assets.generators'))->toContain('splicewire:beam:generate:client')
        ->and(config('beam.seed.scenarios'))->toBe([])
        ->and(config('webhooks.outbound.backoff'))->toBe([10, 30, 60, 120])
        ->and(config()->has('beam.brand.contact'))->toBeTrue();
});

/*
 * config-sections 13, review r1 — each map-shaped key holds a POPULATED host map: the schema accepts it (a JSON object,
 * not the list a bare array declared) and the coverage walk finds every key described. realm_map's values are lists,
 * which #[MapValues] cannot type for coverage yet, so it is opaque (a typed map of lists is a ticket 13 follow-on).
 */
dataset('beam populated maps', [
    'realm_gates' => ['beam.core', BeamCoreSection::class, 'beam/core', 'realm_gates', [
        'operator' => ['entitlement' => 'app-operator', 'mode' => 'hard'],
        'studio' => ['entitlement' => 'go-songwriter', 'mode' => 'soft', 'upsell' => ['title' => 'Go Songwriter', 'cta' => 'Upgrade']],
        'reports' => ['entitlement' => 'reports.view'],
    ]],
    'discovery.probes' => ['beam.core', BeamCoreSection::class, 'beam/core', 'discovery.probes', ['require.root' => 'App\\Http\\Discovery\\RootRoleProbe']],
    'intake.slugs' => ['beam.core', BeamCoreSection::class, 'beam/core', 'intake.slugs', ['waitlist/1' => 'https://example.test/schemas/intake/waitlist']],
    'resources.realm_map' => ['beam.core', BeamCoreSection::class, 'beam/core', 'resources.realm_map', ['operator' => ['plans', 'tenants']]],
    'scenarios' => ['beam.seed', BeamSeedSection::class, 'beam/seed', 'scenarios', [
        'staging' => ['include' => ['demo']],
        'local' => ['include' => ['demo'], 'exclude' => ['splicewire/laravel-beam-tenancy']],
    ]],
    'surgeon.spec_exclusions' => ['beam.client', BeamClientSection::class, 'beam/client', 'surgeon.spec_exclusions', ['api/internal/*' => 'not part of the public SDK']],
]);

it('accepts a populated host map and covers every key in it', function (string $root, string $class, string $file, string $key, array $map): void {
    $values = require beamPackageConfigFile($file);
    data_set($values, $key, $map);

    expect(app(AcceptanceGate::class)->accepts($values, app(ConfigSectionSchema::class)->for($class)))->toBeTrue()
        ->and(ConfigSectionCoverage::uncovered($class, $values))->toBe([]);
})->with('beam populated maps');

it('refuses a map entry of the wrong shape', function (string $root, string $class, string $file, string $key, array $wrong): void {
    $values = require beamPackageConfigFile($file);
    data_set($values, $key, $wrong);

    expect(app(AcceptanceGate::class)->accepts($values, app(ConfigSectionSchema::class)->for($class)))->toBeFalse();
})->with([
    'realm_gates without an entitlement' => ['beam.core', BeamCoreSection::class, 'beam/core', 'realm_gates', ['operator' => ['mode' => 'hard']]],
    'a probe that is not a class name' => ['beam.core', BeamCoreSection::class, 'beam/core', 'discovery.probes', ['require.root' => 5]],
    'a slug that is not a schema' => ['beam.core', BeamCoreSection::class, 'beam/core', 'intake.slugs', ['waitlist/1' => ['x']]],
    'a realm_map entry that is not a list' => ['beam.core', BeamCoreSection::class, 'beam/core', 'resources.realm_map', ['operator' => 'plans']],
    'a scenario include that is not a list of strings' => ['beam.seed', BeamSeedSection::class, 'beam/seed', 'scenarios', ['staging' => ['include' => [5]]]],
    'a spec exclusion with no reason' => ['beam.client', BeamClientSection::class, 'beam/client', 'surgeon.spec_exclusions', ['api/internal/*' => true]],
]);

/*
 * config-sections 13, unit 1b — beam.core.realms holds `classes` plus a profile per realm, keyed by realm name. The
 * shapes are the readers': RealmProfiles::for() (label, home, surface) and ::gate() (entitlement, mode, upsell), the
 * host operator profile (the app's config/beam/core.php), and beam-exec's WiresExecRealm::EXEC_PROFILE. A fixed key
 * beside a typed map is not yet expressible, so realms is opaque (ticket 13 follow-on); classes stays item-typed.
 */
it('accepts realms holding classes plus the operator and exec profiles, and covers them', function (): void {
    $values = require beamPackageConfigFile('beam/core');
    $values['realms'] = [
        'classes' => ['App\\Realms\\StudioRealm'],
        'operator' => ['gate' => ['entitlement' => 'os.operate', 'mode' => 'hard']],
        'exec' => ['label' => 'Board', 'home' => 'exec.home', 'surface' => 'app', 'gate' => ['entitlement' => 'exec.view', 'mode' => 'hard']],
    ];

    expect(app(AcceptanceGate::class)->accepts($values, app(ConfigSectionSchema::class)->for(BeamCoreSection::class)))->toBeTrue()
        ->and(ConfigSectionCoverage::uncovered(BeamCoreSection::class, $values))->toBe([]);
});

it('refuses a string list holding a non-string item', function (string $key): void {
    $values = require beamPackageConfigFile('beam/core');
    data_set($values, $key, ['App\\Ok', 5]);

    expect(app(AcceptanceGate::class)->accepts($values, app(ConfigSectionSchema::class)->for(BeamCoreSection::class)))->toBeFalse();
})->with([
    'events.classes', 'events.discover_paths', 'install.publish_config', 'intake.public_schemas', 'marketing_copy.paths',
    'marketing_copy.providers', 'marketing_copy.attribute_namespaces', 'particle.classes', 'particle.discover_paths', 'realms.classes',
]);
