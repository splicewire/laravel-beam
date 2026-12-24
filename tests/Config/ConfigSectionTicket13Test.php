<?php

namespace Splicewire\Beam\Tests\Config;

use Rushing\Doctor\DoctorStatus;
use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\MapValues;
use Schemastud\DataSchemas\Attributes\Title;
use Schemastud\DataSchemas\Migration\AcceptanceGate;
use Splicewire\Beam\Config\Attributes\ConfigKey;
use Splicewire\Beam\Config\Attributes\ConfigRoot;
use Splicewire\Beam\Config\ConfigSection;
use Splicewire\Beam\Config\ConfigSectionCoverage;
use Splicewire\Beam\Config\ConfigSectionRegistry;
use Splicewire\Beam\Config\ConfigSectionSchema;
use Splicewire\Beam\Config\Generator\ConfigFileOutline;
use Splicewire\Beam\Config\Generator\ConfigSectionInferenceError;
use Splicewire\Beam\Config\Generator\ConfigSectionInferrer;
use Splicewire\Beam\Doctor\ConfigSectionCoverageAudit;
use Splicewire\Beam\Doctor\Support\ConfigRootCensus;
use Splicewire\Beam\Tests\Fixtures\Config\Cs13GateSection;
use Splicewire\Beam\Tests\Fixtures\Config\Ticket13MapNameSection;
use Splicewire\Beam\Tests\Fixtures\Config\Ticket13SnakeSection;
use Splicewire\Beam\Tests\TestCase;

/**
 * The four parts of the config-sections ticket 13 CORE UNIT (ADR-0245, LANE-B-2330):
 *
 * - **Part 1** — an unmappable record key is a LEGIBLE error naming the root, the pointer and the keys, not nette's
 *   `Value '0' is not valid name`.
 * - **Part 2** (condition 2, ONE name source) — the schema and coverage resolve a key's wire name the SAME way the
 *   data-schemas generator does, through {@see \Splicewire\Beam\Config\ConfigWireNames}: a class-level Spatie mapper
 *   and a property `#[MapName]` both land the schema's `x-beam-config` on the wire name, and coverage of the same
 *   wire-keyed config agrees.
 * - **Part 4** (Option B) — a nullable or defaulted key is pruned from `required`, and an empty `#[MapValues]` map
 *   validates through the `anyOf` that admits `[]` beside the object.
 * - **Part 3** — the config-root census classifies each root's owner family and lists the roots unowned by design.
 *
 * And the **Contract step**, which makes the census the gate's skip-set (root 78a46792): the census preconditions 1–4
 * (an exactly spelled `config/` tree, a refused broken `installed.json`, the production population by name, and a
 * package file mapped to its declared root), the third-party exemption of a host-declared root, G1 (a gated root's
 * defect fails) and G2 (an undeclared beam root warns). The doctor tier itself is ConfigSectionDoctorGateTest.
 */
class ConfigSectionTicket13Test extends TestCase
{
    // ---- Part 1: a legible inference error ------------------------------------------------------------------------

    public function test_part1_a_colliding_record_key_throws_a_legible_error_naming_root_pointer_and_keys(): void
    {
        // Two sibling keys reduce to the same property `fooBar`, so one cannot carry a distinct #[MapName]. The record
        // path reaches `mapName()`, which throws naming the root, the pointer and both keys.
        $file = sys_get_temp_dir().'/cs13-collide-'.bin2hex(random_bytes(5)).'.php';
        file_put_contents($file, "<?php return ['foo-bar' => 1, 'foo.bar' => 'two'];");

        try {
            $inferrer = new ConfigSectionInferrer(ConfigFileOutline::of($file));
            $this->expectException(ConfigSectionInferenceError::class);

            try {
                $inferrer->infer('cs13.collide', require $file);
            } catch (ConfigSectionInferenceError $e) {
                $this->assertSame('cs13.collide', $e->root);
                $this->assertContains($e->key, ['foo-bar', 'foo.bar'], 'the offending key is one of the colliding pair');
                $this->assertStringContainsString('cs13.collide', $e->getMessage());
                $this->assertStringContainsString('foo.bar', $e->getMessage());
                $this->assertStringContainsString('foo-bar', $e->getMessage(), 'it names the sibling that also takes the property');
                $this->assertStringContainsString('fooBar', $e->getMessage(), 'it names the property they collide on');
                $this->assertStringNotContainsString('is not valid name', $e->getMessage(), 'not nette\'s opaque message');

                throw $e;
            }
        } finally {
            @unlink($file);
        }
    }

    // ---- Part 2: one wire-name source, schema and coverage agree --------------------------------------------------

    public function test_part2_a_class_level_snake_mapper_keys_the_schema_and_coverage_on_the_same_wire_name(): void
    {
        $schema = app(ConfigSectionSchema::class)->for(Ticket13SnakeSection::class);

        // The generator keyed the document on the wire (snake_case) names; the camelCase PHP names never appear.
        $this->assertArrayHasKey('review_required', $schema['properties']);
        $this->assertArrayHasKey('edit_ability', $schema['properties']);
        $this->assertArrayNotHasKey('reviewRequired', $schema['properties']);

        // x-beam-config lands on the wire name — the same resolution ConfigWireNames gives coverage.
        $this->assertArrayHasKey(ConfigSectionSchema::KEYWORD, $schema['properties']['review_required']);

        // Coverage of the snake-keyed config is fully covered; the camelCase spelling is UNCOVERED, proving coverage
        // resolves the wire name, not the PHP name.
        $this->assertSame([], ConfigSectionCoverage::uncovered(Ticket13SnakeSection::class, ['review_required' => true, 'edit_ability' => 'owner']));
        $this->assertSame(['/reviewRequired'], ConfigSectionCoverage::uncovered(Ticket13SnakeSection::class, ['reviewRequired' => true]));
    }

    public function test_part2_a_property_map_name_keys_the_schema_and_coverage_on_the_same_wire_name(): void
    {
        $schema = app(ConfigSectionSchema::class)->for(Ticket13MapNameSection::class);

        $this->assertArrayHasKey('host-routes', $schema['properties']);
        $this->assertArrayNotHasKey('hostRoutes', $schema['properties']);
        $this->assertArrayHasKey(ConfigSectionSchema::KEYWORD, $schema['properties']['host-routes']);

        $this->assertSame([], ConfigSectionCoverage::uncovered(Ticket13MapNameSection::class, ['host-routes' => ['home' => '/'], 'enabled' => true]));
        $this->assertSame(['/hostRoutes'], ConfigSectionCoverage::uncovered(Ticket13MapNameSection::class, ['hostRoutes' => []]));
    }

    // ---- Part 4: required prune + empty-map anyOf -----------------------------------------------------------------

    public function test_part4_a_nullable_or_defaulted_key_is_pruned_from_required(): void
    {
        $schema = app(ConfigSectionSchema::class)->for(Ticket13SnakeSection::class);
        $required = $schema['required'] ?? [];

        $this->assertContains('review_required', $required, 'a non-nullable key with no default stays required');
        $this->assertNotContains('edit_ability', $required, 'a nullable, defaulted key is pruned');
    }

    public function test_part4_an_empty_map_validates_through_the_any_of(): void
    {
        $schema = app(ConfigSectionSchema::class)->for(Ticket13MapNameSection::class);
        $routes = $schema['properties']['host-routes'];

        $this->assertArrayHasKey('anyOf', $routes, 'the empty-map shape is admitted beside the object');
        $this->assertCount(2, $routes['anyOf']);
        $this->assertArrayHasKey(ConfigSectionSchema::KEYWORD, $routes, 'x-beam-config stays at the property level, beside anyOf, not inside a branch');

        $branches = $routes['anyOf'];
        $this->assertSame('object', $branches[0]['type']);
        $this->assertArrayHasKey('additionalProperties', $branches[0]);
        $this->assertSame('array', $branches[1]['type']);
        $this->assertSame(0, $branches[1]['maxItems']);

        $gate = app(AcceptanceGate::class);
        $this->assertTrue($gate->accepts(['host-routes' => [], 'enabled' => true], $schema), 'an empty map validates');
        $this->assertTrue($gate->accepts(['host-routes' => ['home' => '/'], 'enabled' => true], $schema), 'a populated map validates');
        $this->assertFalse($gate->accepts(['host-routes' => ['a-list-item'], 'enabled' => true], $schema), 'a non-empty list is neither object nor empty array');
        $this->assertFalse($gate->accepts(['host-routes' => null, 'enabled' => true], $schema), 'the non-nullable map still rejects null');
        $this->assertFalse($gate->accepts(['enabled' => true], $schema), 'the non-defaulted map remains required');
    }

    public function test_part4_a_nullable_defaulted_map_accepts_omitted_null_empty_and_populated_values(): void
    {
        $schema = app(ConfigSectionSchema::class)->for(Ticket13NullableDefaultMapSection::class);
        $gate = app(AcceptanceGate::class);

        $this->assertNotContains('routes', $schema['required'] ?? []);
        $this->assertArrayHasKey(ConfigSectionSchema::KEYWORD, $schema['properties']['routes']);

        foreach ([
            'omitted' => [],
            'legacy null' => ['routes' => null],
            'empty map' => ['routes' => []],
            'populated map' => ['routes' => ['home' => '/']],
        ] as $case => $values) {
            $values = ['enabled' => true] + $values;
            $this->assertTrue($gate->accepts($values, $schema), $case.' must validate: '.json_encode($schema, JSON_THROW_ON_ERROR));
            $this->assertSame([], ConfigSectionCoverage::uncovered(Ticket13NullableDefaultMapSection::class, $values));
        }
    }

    public function test_part4_a_nullable_defaulted_map_still_refuses_lists_and_non_string_values(): void
    {
        $schema = app(ConfigSectionSchema::class)->for(Ticket13NullableDefaultMapSection::class);
        $gate = app(AcceptanceGate::class);

        $this->assertFalse($gate->accepts(['enabled' => true, 'routes' => ['not-a-map']], $schema));
        $this->assertFalse($gate->accepts(['enabled' => true, 'routes' => ['home' => 42]], $schema));
    }

    public function test_part4_a_nullable_inline_record_never_gains_an_empty_array_branch(): void
    {
        foreach ([false, true] as $additionalProperties) {
            $record = [
                'type' => ['object', 'null'],
                'properties' => ['name' => ['type' => 'string']],
                'required' => ['name'],
                'additionalProperties' => $additionalProperties,
            ];
            $schema = $this->inlineRecordSchema($record);
            $actual = $schema['properties']['record'];
            unset($actual[ConfigSectionSchema::KEYWORD]);

            $this->assertSame($record, $actual, 'boolean additionalProperties does not declare a typed map');
            $this->assertFalse(app(AcceptanceGate::class)->accepts(['enabled' => true, 'record' => []], $schema));
            $this->assertTrue(app(AcceptanceGate::class)->accepts(['enabled' => true, 'record' => null], $schema));
            $this->assertTrue(app(AcceptanceGate::class)->accepts(['enabled' => true, 'record' => ['name' => 'example']], $schema));
        }
    }

    public function test_part4_a_non_nullable_inline_record_is_excluded_from_the_map_branch(): void
    {
        foreach ([false, true] as $additionalProperties) {
            $record = [
                'type' => 'object',
                'properties' => ['name' => ['type' => 'string']],
                'required' => ['name'],
                'additionalProperties' => $additionalProperties,
            ];
            $schema = $this->inlineRecordSchema($record, Ticket13RequiredInlineRecordSection::class);
            $this->assertContains('record', $schema['required'] ?? []);
            $actual = $schema['properties']['record'];
            unset($actual[ConfigSectionSchema::KEYWORD]);

            $this->assertSame($record, $actual, 'the previously matched inline record is now excluded');
            $this->assertFalse(app(AcceptanceGate::class)->accepts(['enabled' => true, 'record' => []], $schema));
            $this->assertFalse(app(AcceptanceGate::class)->accepts(['enabled' => true, 'record' => null], $schema));
        }
    }

    public function test_part4_a_nullable_inline_record_with_typed_extras_does_not_gain_an_empty_array_branch(): void
    {
        $record = [
            'type' => ['object', 'null'],
            'properties' => ['name' => ['type' => 'string']],
            'required' => ['name'],
            'additionalProperties' => ['type' => 'string'],
        ];
        $schema = $this->inlineRecordSchema($record);
        $actual = $schema['properties']['record'];
        unset($actual[ConfigSectionSchema::KEYWORD]);

        $this->assertSame($record, $actual, 'named record properties plus typed extras are not a MapValues declaration');
        $gate = app(AcceptanceGate::class);
        $this->assertFalse($gate->accepts(['enabled' => true, 'record' => []], $schema));
        $this->assertTrue($gate->accepts(['enabled' => true, 'record' => null], $schema));
        $this->assertTrue($gate->accepts(['enabled' => true, 'record' => ['name' => 'example', 'extra' => 'value']], $schema));
        $this->assertFalse($gate->accepts(['enabled' => true, 'record' => ['name' => 'example', 'extra' => 42]], $schema));
    }

    /** The standard generator uses $ref; these fixtures model a configured generator's inline output. */
    private function inlineRecordSchema(array $record, string $section = Ticket13InlineRecordSection::class): array
    {
        $generator = \Mockery::mock(\Schemastud\DataSchemas\Generators\Generator::class);
        $generator->shouldReceive('generate')->once()->andReturn([
            'type' => 'object',
            'properties' => ['enabled' => ['type' => 'boolean'], 'record' => $record],
            'required' => ['enabled', 'record'],
        ]);

        return (new ConfigSectionSchema($generator))->for($section);
    }

    // ---- Part 3: the census classifies and lists --------------------------------------------------------------------

    public function test_part3_the_census_classifies_families_from_requires_and_lists_only_unowned_by_design(): void
    {
        // Real shapes (LANE-B-2370). Family is decided from declared requires, NOT the vendor prefix or a name list:
        // - a package that requires beam is beam (the `requires` path, not an exact-name list);
        // - a splicewire-named package WITHOUT the beam require is beam-free (the sitemap/mdx/provision shape);
        // - a non-family vendor is third-party; the host and its own config/ tree are host.
        $base = sys_get_temp_dir().'/cs13-census-'.bin2hex(random_bytes(5));

        $fixtures = [
            // name, config files (relative => root), requires, isRoot
            ['splicewire/laravel-beam', ['beam/undeclared.php' => 'beam.undeclared'], [], false],
            ['splicewire/laravel-beam-widgets', ['widgets.php' => 'widgets'], ['splicewire/laravel-beam'], false],
            ['splicewire/laravel-beam-sitemap', ['sitemap.php' => 'sitemap'], ['illuminate/support'], false],
            ['spatie/laravel-medialibrary', ['media-library.php' => 'media-library'], ['illuminate/support'], false],
            ['laravel/framework', ['frameworkmail.php' => 'frameworkmail'], [], false],
            ['the/host-app', ['custom.php' => 'custom'], [], true],
        ];

        $installed = [];

        foreach ($fixtures as [$name, $files, $requires, $isRoot]) {
            $root = $base.'/'.str_replace('/', '_', $name);

            foreach (array_keys($files) as $relative) {
                $path = $root.'/config/'.$relative;
                @mkdir(dirname($path), 0777, true);
                file_put_contents($path, '<?php return [];');
            }

            $installed[] = ['name' => $name, 'path' => $root, 'requires' => $requires, 'isRoot' => $isRoot];
        }

        try {
            $registry = new ConfigSectionRegistry;
            $registry->section(Ticket13SnakeSection::class, owner: 'splicewire/laravel-beam');

            $census = new ConfigRootCensus($registry, $installed);
            $roots = $census->roots();

            // A declared root is owned from the registry; beam itself is on the ladder, so its family is beam.
            $this->assertSame('registry', $roots['cs13.snake']['source']);
            $this->assertTrue($roots['cs13.snake']['declared']);
            $this->assertSame('beam', $roots['cs13.snake']['family']);

            // Undeclared roots, owned from the config/ tree, classified by family from requires.
            $this->assertSame('config-tree', $roots['beam.undeclared']['source']);
            $this->assertFalse($roots['beam.undeclared']['declared']);
            $this->assertSame('beam', $roots['beam.undeclared']['family'], 'beam itself is on the ladder');
            $this->assertSame('beam', $roots['widgets']['family'], 'a package that REQUIRES beam is beam');
            $this->assertSame('beam-free', $roots['sitemap']['family'], 'splicewire-named, no beam require = beam-free');
            $this->assertSame('third-party', $roots['media-library']['family'], 'an unregistered non-family vendor is third-party');
            $this->assertSame('host', $roots['frameworkmail']['family'], 'the Laravel framework package is host, not third-party (coord ruling)');
            $this->assertSame('host', $roots['custom']['family'], 'the host root config/ tree is host');

            // Unowned by design = undeclared AND (beam-free | third-party). A beam or host root that is undeclared is a
            // GAP, not an excuse — it must not appear here.
            $unowned = $census->unownedByDesign();
            $this->assertArrayHasKey('sitemap', $unowned);
            $this->assertArrayHasKey('media-library', $unowned);
            $this->assertArrayNotHasKey('beam.undeclared', $unowned);
            $this->assertArrayNotHasKey('widgets', $unowned);
            $this->assertArrayNotHasKey('frameworkmail', $unowned, 'a host (framework) root is never unowned by design');
            $this->assertArrayNotHasKey('custom', $unowned);
            $this->assertArrayNotHasKey('cs13.snake', $unowned);
        } finally {
            foreach ($fixtures as [$name, $files]) {
                $root = $base.'/'.str_replace('/', '_', $name);

                foreach (array_keys($files) as $relative) {
                    @unlink($root.'/config/'.$relative);
                }

                @rmdir($root.'/config/beam');
                @rmdir($root.'/config');
                @rmdir($root);
            }

            @rmdir($base);
        }
    }

    public function test_part3_the_production_population_path_classifies_the_whole_install_without_a_caller_list(): void
    {
        // review-r1 HIGH: the census must run through its PRODUCTION population (Composer installed.json + host root),
        // not only a caller-supplied list. Constructed with no packages, it reads the whole install and classifies it.
        $registry = new ConfigSectionRegistry;
        $census = new ConfigRootCensus($registry);

        $roots = $census->roots();
        $this->assertNotEmpty($roots, 'the production read discovers installed + host config roots');

        // Every classification is one of the four families, and the unowned-by-design set obeys its predicate.
        foreach ($roots as $entry) {
            $this->assertContains($entry['family'], ['host', 'beam', 'beam-free', 'third-party'], "{$entry['root']} has a valid family");
        }

        // beam itself is installed in this suite and must classify as beam through the requires ladder, from the
        // production read alone.
        $beam = array_values(array_filter($roots, static fn (array $e): bool => $e['owner'] === 'splicewire/laravel-beam'));
        if ($beam !== []) {
            $this->assertSame('beam', $beam[0]['family'], 'the beam package classifies beam through the production read');
        }

        foreach ($census->unownedByDesign() as $entry) {
            $this->assertFalse($entry['declared']);
            $this->assertContains($entry['family'], ['beam-free', 'third-party']);
        }
    }

    // ---- The Contract step: the census as the gate's skip-set ------------------------------------------------------

    /** @var list<string> fixture trees a test made, removed in tearDown */
    private array $trees = [];

    protected function tearDown(): void
    {
        foreach ($this->trees as $tree) {
            if (! is_dir($tree)) {
                continue;
            }

            $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tree, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

            foreach ($entries as $entry) {
                /** @var \SplFileInfo $entry */
                $entry->isDir() && ! $entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }

            rmdir($tree);
        }

        $this->trees = [];

        parent::tearDown();
    }

    /**
     * A fixture install: each package's tree under a fresh temp dir, with the files it names.
     *
     * @param  list<array{0: string, 1: list<string>, 2?: list<string>, 3?: bool}>  $packages  name, files relative to
     *                                                                                         the package (`config/x.php`), requires, isRoot
     * @return array{0: list<array{name: string, path: string, requires: list<string>, isRoot: bool}>, 1: string} the
     *                                                                                                            installed entries, and the temp dir
     */
    private function install(array $packages): array
    {
        $base = sys_get_temp_dir().'/cs13ct-'.bin2hex(random_bytes(5));
        mkdir($base);
        $this->trees[] = $base;
        $installed = [];

        foreach ($packages as $package) {
            [$name, $files] = $package;
            $path = $base.'/'.str_replace('/', '_', $name);
            @mkdir($path, 0777, true);

            foreach ($files as $relative) {
                @mkdir(dirname($path.'/'.$relative), 0777, true);
                file_put_contents($path.'/'.$relative, '<?php return [];');
            }

            $installed[] = ['name' => $name, 'path' => (string) realpath($path), 'requires' => $package[2] ?? [], 'isRoot' => $package[3] ?? false];
        }

        return [$installed, $base];
    }

    /** The coverage audit over a given census, through its census seam. */
    private function auditOver(ConfigSectionRegistry $registry, \Closure $census): ConfigSectionCoverageAudit
    {
        return new class($registry, $census) extends ConfigSectionCoverageAudit
        {
            public function __construct(ConfigSectionRegistry $sections, private \Closure $make)
            {
                parent::__construct($sections);
            }

            protected function census(): ConfigRootCensus
            {
                return ($this->make)($this->sections);
            }
        };
    }

    /**
     * @param  list<\Rushing\Doctor\Finding>  $findings
     * @return list<\Rushing\Doctor\Finding>
     */
    private function about(array $findings, string $needle): array
    {
        return array_values(array_filter($findings, static fn ($f): bool => str_contains($f->detail, $needle)));
    }

    public function test_precondition_1_a_config_dir_spelled_otherwise_is_not_a_config_tree(): void
    {
        // symfony/http-kernel ships `Config/FileLocator.php`, a class. On a case-insensitive filesystem is_dir('config')
        // finds it, and the census once held the junk root `FileLocator`.
        [$installed] = $this->install([
            ['symfony/http-kernel', ['Config/FileLocator.php']],
            ['acme/config-real', ['config/acme.php']],
        ]);

        $roots = (new ConfigRootCensus(new ConfigSectionRegistry, $installed))->roots();

        $this->assertArrayNotHasKey('FileLocator', $roots);
        $this->assertSame(['acme'], array_keys($roots), 'only the tree spelled exactly config/ is read');
    }

    public function test_precondition_2_a_missing_malformed_or_misshapen_installed_json_throws(): void
    {
        [, $base] = $this->install([]);
        $cases = [
            'missing' => [null, \RuntimeException::class, 'not found'],
            'not JSON' => ['{"packages": [', \JsonException::class, null],
            'no packages list' => ['{"packages": {"a": {"name": "x/y"}}}', \RuntimeException::class, 'no packages list'],
            'a Composer 1 bare list' => ['[{"name": "x/y"}]', \RuntimeException::class, 'no packages list'],
            'a package without a name' => ['{"packages": [{"install-path": "../x/y"}]}', \RuntimeException::class, 'package #0 has no name'],
            // build-qa, cs13ct: a malformed field that decides the family is refused, never read as "requires nothing".
            'a require that is a string' => ['{"packages": [{"name": "splicewire/laravel-beam-foo", "install-path": "../x", "require": "invalid"}]}', \RuntimeException::class, 'package splicewire/laravel-beam-foo has a malformed require'],
            'a require that is a list' => ['{"packages": [{"name": "splicewire/laravel-beam-foo", "install-path": "../x", "require": ["splicewire/laravel-beam"]}]}', \RuntimeException::class, 'has a malformed require'],
            'an install-path that is not a string' => ['{"packages": [{"name": "splicewire/laravel-beam-foo", "install-path": 5}]}', \RuntimeException::class, 'has a malformed install-path'],
        ];

        foreach ($cases as $case => [$contents, $exception, $message]) {
            $file = $base.'/'.str_replace(' ', '-', $case).'.json';

            if ($contents !== null) {
                file_put_contents($file, $contents);
            }

            try {
                (new ConfigRootCensus(new ConfigSectionRegistry, null, $file))->roots();
                $this->fail("{$case}: the census read a broken installed.json without throwing");
            } catch (\Throwable $e) {
                $this->assertInstanceOf($exception, $e, $case);

                if ($message !== null) {
                    $this->assertStringContainsString($message, $e->getMessage(), $case);
                }
            }
        }

        // A well-formed file still reads: a metapackage (no install path) and an absent or empty require are valid.
        file_put_contents($base.'/good.json', '{"packages": [{"name": "x/meta", "type": "metapackage"}, {"name": "x/empty", "require": []}, {"name": "x/none"}]}');
        $this->assertIsArray((new ConfigRootCensus(new ConfigSectionRegistry, null, $base.'/good.json'))->roots());
    }

    public function test_precondition_2_a_package_with_no_tree_still_carries_the_beam_ladder_in_the_production_read(): void
    {
        // build-qa, cs13ct: dropping a metapackage or a package whose tree is missing would cut the ladder, and its
        // requirers would read beam-free (exempt). Through the production installed.json reader, both keep it.
        [, $base] = $this->install([
            ['splicewire/laravel-beam-foo', ['config/cs13foo.php']],
            ['splicewire/laravel-beam-bar', ['config/cs13bar.php']],
        ]);
        mkdir($base.'/composer');
        file_put_contents($base.'/composer/installed.json', json_encode(['packages' => [
            ['name' => 'acme/beam-meta', 'type' => 'metapackage', 'require' => ['splicewire/laravel-beam' => '*']],
            ['name' => 'splicewire/laravel-beam-foo', 'install-path' => '../splicewire_laravel-beam-foo', 'require' => ['acme/beam-meta' => '*']],
            ['name' => 'splicewire/laravel-beam-gone', 'install-path' => '../not-installed', 'require' => ['splicewire/laravel-beam' => '*']],
            ['name' => 'splicewire/laravel-beam-bar', 'install-path' => '../splicewire_laravel-beam-bar', 'require' => ['splicewire/laravel-beam-gone' => '*']],
        ]]));

        $census = new ConfigRootCensus(new ConfigSectionRegistry, null, $base.'/composer/installed.json');
        $roots = $census->roots();

        $this->assertSame('beam', $roots['cs13foo']['family'], 'through a metapackage');
        $this->assertSame('beam', $roots['cs13bar']['family'], 'through a package whose tree is missing');
        $this->assertFalse(ConfigRootCensus::exempt($roots['cs13foo']));
        $this->assertArrayHasKey('cs13bar', $census->undeclaredOnLadder());
    }

    public function test_precondition_2_a_census_over_a_broken_installed_json_reports_warn_and_exempts_nothing(): void
    {
        [, $base] = $this->install([]);
        file_put_contents($base.'/installed.json', '{"packages": "nope"}');

        // A third-party-owned section with an uncovered key: exempt under a census, but there is no census.
        $registry = new ConfigSectionRegistry;
        $registry->section(Cs13GateSection::class, owner: 'acme/widgets');
        config()->set('cs13.gate', ['enabled' => true, 'label' => 'x', 'planted' => 1]);

        $findings = $this->auditOver($registry, static fn ($sections) => new ConfigRootCensus($sections, null, $base.'/installed.json'))->run();

        $census = $this->about($findings, 'ownership census not taken');
        $this->assertCount(1, $census);
        $this->assertSame(DoctorStatus::Warn, $census[0]->status);
        $this->assertStringContainsString('no packages list', $census[0]->detail);

        $planted = $this->about($findings, '/planted');
        $this->assertCount(1, $planted);
        $this->assertSame(DoctorStatus::Fail, $planted[0]->status, 'with no census, nothing is known exempt');
    }

    public function test_precondition_4_a_registered_package_file_maps_to_its_declared_root_not_its_path(): void
    {
        // market-packages ships config/beam/market-packages.php and merges it under beam.market_packages.
        [$installed, $base] = $this->install([
            ['splicewire/laravel-beam', []],
            ['splicewire/laravel-market-packages', ['config/beam/market-packages.php'], ['splicewire/laravel-beam']],
        ]);

        $registry = new ConfigSectionRegistry;
        $registry->section(Ticket13UnderscoreRootSection::class, owner: 'splicewire/laravel-market-packages', packageFile: $base.'/splicewire_laravel-market-packages/config/beam/market-packages.php');

        $census = new ConfigRootCensus($registry, $installed);
        $roots = $census->roots();

        $this->assertArrayHasKey('beam.market_packages', $roots);
        $this->assertTrue($roots['beam.market_packages']['declared']);
        $this->assertArrayNotHasKey('beam.market-packages', $roots, 'the file path is not a second, undeclarable root');
        $this->assertSame([], $census->undeclaredOnLadder());

        // Unregistered, the same file is still censused by its path, so the gap stays visible.
        $this->assertArrayHasKey('beam.market-packages', (new ConfigRootCensus(new ConfigSectionRegistry, $installed))->undeclaredOnLadder());
    }

    public function test_precondition_3_the_production_population_names_host_beam_free_and_third_party_roots(): void
    {
        // The suite's own install (beam is the root package, so its config/ tree is host). The named roots are the ones
        // beam's lock ships; a lock change that drops one is a fixture change here, not a census bug.
        $roots = (new ConfigRootCensus(new ConfigSectionRegistry))->roots();

        $expect = [
            'webhooks' => ['host', 'host'],
            'beam.core' => ['host', 'host'],
            'mail' => ['laravel/framework', 'host'],
            'surgeon' => ['rushing/laravel-surgeon', 'beam-free'],
            'data-schemas' => ['schemastud/laravel-data-schemas', 'beam-free'],
            'data' => ['spatie/laravel-data', 'third-party'],
            'permission' => ['spatie/laravel-permission', 'third-party'],
        ];

        foreach ($expect as $root => [$owner, $family]) {
            $this->assertArrayHasKey($root, $roots, "{$root} is censused from the production read");
            $this->assertSame($owner, $roots[$root]['owner'], "{$root} owner");
            $this->assertSame($family, $roots[$root]['family'], "{$root} family");
            $this->assertSame('config-tree', $roots[$root]['source'], "{$root} source");
        }

        $this->assertArrayNotHasKey('FileLocator', $roots, 'symfony Config/ class dir is not a config tree (precondition 1)');
    }

    public function test_a_host_declared_root_that_a_third_party_package_ships_is_exempt_and_reported_as_info(): void
    {
        // The flagship declares media-library (owner host), but spatie ships the file (root 6434c895).
        [$installed] = $this->install([
            ['spatie/laravel-medialibrary', ['config/media-library.php'], ['illuminate/support']],
            ['the/host-app', ['config/custom.php'], [], true],
        ]);

        $registry = new ConfigSectionRegistry;
        $registry->section(Ticket13MediaSection::class, owner: 'host');
        config()->set('media-library', ['disk_name' => 'public', 'planted' => 1]);

        $census = new ConfigRootCensus($registry, $installed);
        $entry = $census->roots()['media-library'];

        $this->assertSame('host', $entry['family']);
        $this->assertSame('spatie/laravel-medialibrary', $entry['shippedBy']);
        $this->assertSame('third-party', $entry['shippedFamily']);
        $this->assertTrue(ConfigRootCensus::exempt($entry));

        $findings = $this->auditOver($registry, static fn ($sections) => new ConfigRootCensus($sections, $installed))->run();
        $planted = $this->about($findings, 'media-library: 1 key(s)');

        $this->assertCount(1, $planted);
        $this->assertSame(DoctorStatus::Pass, $planted[0]->status);
        $this->assertStringStartsWith('info, exempt from the gate (third-party root): ', $planted[0]->detail);
        $this->assertStringContainsString('Declared but exempt from the gate: media-library (package host, family host, by registry, shipped by spatie/laravel-medialibrary)', implode("\n", array_map(static fn ($f) => $f->detail, $findings)));

        // The host alone shipping it does not exempt it: the same declaration is gated.
        [$hostOnly] = $this->install([['the/host-app', ['config/media-library.php'], [], true]]);
        $gated = $this->about($this->auditOver($registry, static fn ($sections) => new ConfigRootCensus($sections, $hostOnly))->run(), 'media-library: 1 key(s)');

        $this->assertCount(1, $gated);
        $this->assertSame(DoctorStatus::Fail, $gated[0]->status);
    }

    public function test_g1_a_gated_root_with_an_uncovered_key_or_a_draft_fails(): void
    {
        [$installed] = $this->install([['splicewire/laravel-beam', []]]);

        $registry = new ConfigSectionRegistry;
        $registry->section(Cs13GateSection::class, owner: 'splicewire/laravel-beam');
        $registry->section(Ticket13UnderscoreRootSection::class, owner: 'splicewire/laravel-beam');
        config()->set('cs13.gate', ['enabled' => true, 'label' => 'x', 'planted' => 1]);
        config()->set('beam.market_packages', ['enabled' => true]);

        $findings = $this->auditOver($registry, static fn ($sections) => new ConfigRootCensus($sections, $installed))->run();

        $uncovered = $this->about($findings, 'cs13.gate: 1 key(s) in config() are covered by no section key');
        $this->assertCount(1, $uncovered);
        $this->assertSame(DoctorStatus::Fail, $uncovered[0]->status);

        $drafts = $this->about($findings, 'beam.market_packages: 1 key(s) have no description');
        $this->assertCount(1, $drafts);
        $this->assertSame(DoctorStatus::Fail, $drafts[0]->status);
    }

    public function test_g2_an_undeclared_beam_root_reports_warn_and_never_fails(): void
    {
        [$installed] = $this->install([
            ['splicewire/laravel-beam', ['config/beam/undeclared.php']],
            ['splicewire/laravel-beam-sitemap', ['config/sitemap.php'], ['illuminate/support']],
            ['spatie/laravel-data', ['config/data.php']],
        ]);

        $registry = new ConfigSectionRegistry;
        $registry->section(Cs13GateSection::class, owner: 'splicewire/laravel-beam');
        config()->set('cs13.gate', ['enabled' => true, 'label' => 'x']);

        $findings = $this->auditOver($registry, static fn ($sections) => new ConfigRootCensus($sections, $installed))->run();

        $undeclared = $this->about($findings, 'beam-ladder root(s) have no Config Section yet');
        $this->assertCount(1, $undeclared);
        $this->assertSame(ConfigSectionCoverageAudit::UNDECLARED, $undeclared[0]->status);
        $this->assertSame(DoctorStatus::Warn, $undeclared[0]->status);
        $this->assertStringContainsString('1 beam-ladder root(s)', $undeclared[0]->detail);
        $this->assertStringContainsString('beam.undeclared (package splicewire/laravel-beam, family beam, by config-tree)', $undeclared[0]->detail);

        $info = $this->about($findings, 'Config root ownership (info)');
        $this->assertCount(1, $info);
        $this->assertSame(DoctorStatus::Pass, $info[0]->status);
        $this->assertStringContainsString('sitemap (package splicewire/laravel-beam-sitemap, family beam-free', $info[0]->detail);
        $this->assertStringContainsString('data (package spatie/laravel-data, family third-party', $info[0]->detail);

        foreach ($findings as $finding) {
            $this->assertNotSame(DoctorStatus::Fail, $finding->status, $finding->detail);
        }
    }

    public function test_part3_a_census_that_cannot_be_taken_reports_warn_not_pass(): void
    {
        // LANE-B-2370 MEDIUM: a census that throws during discovery or classification is INDETERMINATE, not a pass —
        // a status-based consumer or the gate must not read it as a valid empty skip-set.
        $registry = new ConfigSectionRegistry;

        $audit = new class($registry) extends ConfigSectionCoverageAudit
        {
            protected function census(): ConfigRootCensus
            {
                return new class($this->sections) extends ConfigRootCensus
                {
                    public function roots(): array
                    {
                        throw new \RuntimeException('installed.json unreadable');
                    }
                };
            }
        };

        $findings = $audit->run();
        $ownership = array_values(array_filter($findings, static fn ($f): bool => str_contains($f->detail, 'ownership census not taken')));

        $this->assertCount(1, $ownership);
        $this->assertSame(DoctorStatus::Warn, $ownership[0]->status, 'a failed census is indeterminate, not a pass');
        $this->assertStringContainsString('installed.json unreadable', $ownership[0]->detail);
    }
}

#[ConfigRoot(root: 'cs13.nullable-map', title: 'Nullable map section')]
class Ticket13NullableDefaultMapSection extends ConfigSection
{
    /** @param  array<string, string>|null  $routes */
    public function __construct(
        #[ConfigKey]
        public bool $enabled,
        #[ConfigKey, MapValues('string')]
        public ?array $routes = [],
    ) {}
}

#[ConfigRoot(root: 'cs13.inline-record', title: 'Inline record section')]
class Ticket13InlineRecordSection extends ConfigSection
{
    public function __construct(
        #[ConfigKey]
        public bool $enabled,
        #[ConfigKey]
        public ?Ticket13InlineRecordData $record = null,
    ) {}
}

class Ticket13InlineRecordData extends \Splicewire\Beam\Data\BeamData
{
    public function __construct(public string $name) {}
}

#[ConfigRoot(root: 'cs13.required-inline-record', title: 'Required inline record section')]
class Ticket13RequiredInlineRecordSection extends ConfigSection
{
    public function __construct(
        #[ConfigKey]
        public bool $enabled,
        #[ConfigKey]
        public Ticket13InlineRecordData $record,
    ) {}
}

/** precondition 4: a runtime root spelled with an underscore, over a file whose path spells it with a dash. */
#[ConfigRoot(root: 'beam.market_packages', title: 'Market packages')]
class Ticket13UnderscoreRootSection extends ConfigSection
{
    public function __construct(
        #[ConfigKey]
        public bool $enabled = true,
    ) {}
}

/** The flagship's host-declared root over a file spatie ships. */
#[ConfigRoot(root: 'media-library', title: 'Media library', description: 'Where media is stored.')]
class Ticket13MediaSection extends ConfigSection
{
    public function __construct(
        #[Title('Disk'), Description('The disk media is stored on.')]
        #[ConfigKey]
        public string $disk_name = 'public',
    ) {}
}
