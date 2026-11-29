<?php

namespace Splicewire\Beam\Tests\Config;

use Schemastud\DataSchemas\Attributes\MapValues;
use Schemastud\DataSchemas\Contracts\SchemaIdentity;
use Schemastud\DataSchemas\Migration\AcceptanceGate;
use Splicewire\Beam\Config\Attributes\ConfigKey;
use Splicewire\Beam\Config\Attributes\ConfigRoot;
use Splicewire\Beam\Config\ConfigSection;
use Splicewire\Beam\Config\ConfigSectionSchema;
use Splicewire\Beam\Data\BeamData;
use Splicewire\Beam\Tests\TestCase;

// Two Data classes sharing one short name in different namespaces — a single-line-namespace file cannot declare them.
require_once __DIR__.'/Fixtures/CsCollidingShortNames.php';

/**
 * The empty-map admission below a $def (config-sections cs13 W5 U1).
 *
 * {@see ConfigSectionSchema::annotated()} wraps an empty `#[MapValues]` map in `{anyOf: [<map>, {type: array,
 * maxItems: 0}]}` so the package default (PHP `[]`, which JSON-encodes as an array) validates against the map's
 * `type: object`. It did so only for the section's TOP-LEVEL properties: it iterates the section key class's own
 * `properties` and never descends into `$defs`. A `#[MapValues]` map nested in a Data class — at any depth — therefore
 * shipped its empty default as a JSON array and FAILED the map's `type: object` (the shape the market/docs units had to
 * work around with a nullable `?array` + ship-null). This proves the admission reaches a nested map, at one and two
 * levels of nesting, nullable or not, while a populated map still type-checks its values and a non-empty list is still
 * rejected.
 *
 * Every payload supplies EVERY property of each nested object. The generator marks every promoted property required and
 * `annotated()` prunes `required` only at the top level (a nested object merges `replace`, so a provided object is
 * complete) — so a sparse nested object would be rejected for a MISSING property, which has nothing to do with the
 * empty-map type under test. Complete payloads isolate the one defect this unit fixes. Top-level behaviour is unchanged
 * (covered by {@see ConfigSectionTicket13Test} Part 4).
 */
class ConfigSectionNestedMapTest extends TestCase
{
    private function schema(): array
    {
        return app(ConfigSectionSchema::class)->for(CsNestedMapSection::class);
    }

    private function gate(): AcceptanceGate
    {
        return app(AcceptanceGate::class);
    }

    /**
     * A complete config, with the holder's three properties overridable so a test varies exactly one.
     *
     * @param  array<string, mixed>  $holder
     */
    private function accepts(array $holder = []): bool
    {
        $complete = [
            'required_map' => ['home' => '/'],
            'nullable_map' => ['theme' => 'dark'],
            'deeper' => ['deep_map' => ['k' => 'v']],
        ];

        return $this->gate()->accepts(
            ['enabled' => true, 'holder' => [...$complete, ...$holder]],
            $this->schema(),
        );
    }

    // ---- schema shape: each nested map gains the empty-array branch, beside the object ----------------------------

    public function test_a_nested_map_property_gains_the_empty_array_any_of_in_its_def(): void
    {
        $def = $this->schema()['$defs']['CsNestedMapHolder'] ?? [];

        foreach (['required_map', 'nullable_map'] as $wire) {
            $property = $def['properties'][$wire] ?? [];

            $this->assertArrayHasKey('anyOf', $property, "{$wire} nested in a \$def is admitted the empty-array shape");
            $this->assertCount(2, $property['anyOf']);
            $this->assertContains('object', (array) $property['anyOf'][0]['type'], "{$wire}'s first branch is the map object");
            $this->assertArrayHasKey('additionalProperties', $property['anyOf'][0], "{$wire} keeps its typed values");
            $this->assertSame('array', $property['anyOf'][1]['type']);
            $this->assertSame(0, $property['anyOf'][1]['maxItems']);
        }
    }

    public function test_a_doubly_nested_map_also_gains_the_empty_array_any_of(): void
    {
        $deep = $this->schema()['$defs']['CsDeepMapHolder']['properties']['deep_map'] ?? [];

        $this->assertArrayHasKey('anyOf', $deep, 'a map two levels down is admitted the same empty-array shape');
        $this->assertSame('array', $deep['anyOf'][1]['type']);
        $this->assertSame(0, $deep['anyOf'][1]['maxItems']);
    }

    // ---- validation: each case isolated (one empty map among complete props) so Opis maxErrors can mask none ------

    public function test_an_empty_non_null_nested_map_validates(): void
    {
        // Case (a): the package default of a non-null nested map is PHP [] -> a JSON array. Before the fix this fails
        // the nested map's type:object.
        $this->assertTrue($this->accepts(['required_map' => []]), 'an empty non-null nested map validates through the anyOf');
    }

    public function test_an_empty_nullable_nested_map_validates(): void
    {
        // Case (b): a nullable nested map that ships [] (not null) is still an array.
        $this->assertTrue($this->accepts(['nullable_map' => []]), 'an empty nullable nested map validates through the anyOf');
    }

    public function test_a_null_nullable_nested_map_still_validates(): void
    {
        // Case (c), the control: null was always admitted by the type [object, null] and must stay admitted.
        $this->assertTrue($this->accepts(['nullable_map' => null]), 'a null nullable nested map validates (unchanged by the fix)');
    }

    public function test_an_empty_doubly_nested_map_validates(): void
    {
        $this->assertTrue($this->accepts(['deeper' => ['deep_map' => []]]), 'an empty map two levels down validates through the anyOf');
    }

    public function test_a_populated_nested_map_type_checks_its_values(): void
    {
        $this->assertTrue($this->accepts(), 'a fully populated config validates as objects of declared values');
        $this->assertFalse($this->accepts(['required_map' => ['home' => 42]]), 'a non-string value in a nested map is still rejected');
    }

    public function test_a_non_empty_list_is_still_rejected_for_a_nested_map(): void
    {
        $this->assertFalse($this->accepts(['required_map' => ['a-list-item']]), 'a non-empty list is neither the map object nor the empty array');
        $this->assertFalse($this->accepts(['deeper' => ['deep_map' => ['a-list-item']]]), 'a non-empty list two levels down is still rejected');
    }

    public function test_every_empty_nested_map_is_admitted_independently(): void
    {
        // The three empty-map positions, each asserted on its own so neither the non-null, the nullable, nor the deep
        // case can mask another (Opis stops at the first failing keyword; isolating each case sidesteps that entirely).
        $this->assertTrue($this->accepts(['required_map' => []]), 'non-null empty nested map');
        $this->assertTrue($this->accepts(['nullable_map' => []]), 'nullable empty nested map');
        $this->assertTrue($this->accepts(['deeper' => ['deep_map' => []]]), 'deep empty nested map');
    }

    // ---- R2: a nested class ref'd by an ABSOLUTE versioned $id (SchemaIdentity), not #/$defs/Short ----------------

    /**
     * A nested class that implements SchemaIdentity is keyed in `$defs` by its absolute versioned `$id` and ref'd by
     * that id — never `#/$defs/<short>`. Resolving its def by ReflectionClass short name (the R1 fix) missed it, so a
     * `#[MapValues]` map on it kept the bare `type: object` and still rejected its empty default. The fix follows the
     * property's actual `$ref` instead. Needs an absolute `data-schemas.base_uri` to mint the versioned id.
     */
    private function identitySchema(): array
    {
        config()->set('data-schemas.base_uri', 'https://schemas.cs13.test');

        return app(ConfigSectionSchema::class)->for(CsIdentityMapSection::class);
    }

    /** The holder's def, reached by FOLLOWING the top-level `identity` property's $ref (absolute id => that same key). */
    private function identityHolderDef(array $schema): array
    {
        $ref = $schema['properties']['identity']['$ref'] ?? '';
        $key = str_starts_with($ref, '#/$defs/') ? substr($ref, strlen('#/$defs/')) : $ref;

        return $schema['$defs'][$key] ?? [];
    }

    /** @param  array<string, mixed>  $holder */
    private function identityAccepts(array $schema, array $holder = []): bool
    {
        $complete = ['id_map' => ['home' => '/'], 'id_nullable_map' => ['theme' => 'dark']];

        return $this->gate()->accepts(
            ['enabled' => true, 'identity' => [...$complete, ...$holder]],
            $schema,
        );
    }

    public function test_a_map_in_a_schema_identity_def_gains_the_empty_array_any_of(): void
    {
        $schema = $this->identitySchema();

        // Premise: this nested class is ref'd by its absolute versioned $id, never #/$defs/<short>, so a short-name
        // $def lookup (the R1 fix) cannot reach it. Asserted here so the shape check below has a documented reason.
        $ref = $schema['properties']['identity']['$ref'] ?? '';
        $this->assertStringStartsWith('https://schemas.cs13.test', $ref, 'a SchemaIdentity holder is ref\'d by its absolute versioned $id');
        $this->assertStringNotContainsString('$defs', $ref, 'it is NOT a #/$defs/<short> reference');

        $def = $this->identityHolderDef($schema);

        foreach (['id_map', 'id_nullable_map'] as $wire) {
            $property = $def['properties'][$wire] ?? [];

            $this->assertArrayHasKey('anyOf', $property, "{$wire} in a SchemaIdentity def is admitted the empty-array shape");
            $this->assertSame('array', $property['anyOf'][1]['type']);
            $this->assertSame(0, $property['anyOf'][1]['maxItems']);
        }
    }

    public function test_an_empty_map_in_a_schema_identity_def_validates_through_the_gate(): void
    {
        $schema = $this->identitySchema();

        $this->assertTrue($this->identityAccepts($schema, ['id_map' => []]), 'empty non-null map in a SchemaIdentity def validates');
        $this->assertTrue($this->identityAccepts($schema, ['id_nullable_map' => []]), 'empty nullable map in a SchemaIdentity def validates');
        $this->assertTrue($this->identityAccepts($schema, ['id_nullable_map' => null]), 'a null nullable map still validates (control)');
        $this->assertTrue($this->identityAccepts($schema), 'a fully populated SchemaIdentity config validates');
        $this->assertFalse($this->identityAccepts($schema, ['id_map' => ['a-list-item']]), 'a non-empty list is still rejected');
    }

    // ---- R3: two DIFFERENT classes sharing one short-name $def — refuse loudly (root ruling f045ebb0) -------------

    public function test_a_shared_short_name_def_throws_naming_both_classes_and_the_def(): void
    {
        // CollideMap\CsCollideShared (a #[MapValues] map `m`) and CollideScalar\CsCollideShared (a plain string `m`)
        // are two DIFFERENT classes the generator collapses onto one #/$defs/CsCollideShared. The admission cannot
        // tell which class the def belongs to, so building the schema REFUSES loudly instead of guessing — naming both
        // class-strings and the shared def key, and how to separate them.
        try {
            app(ConfigSectionSchema::class)->for(CsCollideSection::class);
            $this->fail('expected a short-name collision to throw');
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
            $this->assertStringContainsString(\Splicewire\Beam\Tests\Config\CollideMap\CsCollideShared::class, $message, 'the message names the map-variant class');
            $this->assertStringContainsString(\Splicewire\Beam\Tests\Config\CollideScalar\CsCollideShared::class, $message, 'the message names the scalar-variant class');
            $this->assertStringContainsString('CsCollideShared', $message, 'the message names the shared def key');
        }
    }

    public function test_a_class_reached_by_two_routes_with_no_collision_still_admits_its_empty_map(): void
    {
        // CsTwoRouteSection reaches ONE class, CsTwoRouteHolder, through two different keys (`first` and `second`).
        // Both routes resolve to the SAME $def — that is not a collision (one class, two routes), so nothing throws
        // and the holder's #[MapValues] map still gains the empty-array admission.
        $schema = app(ConfigSectionSchema::class)->for(CsTwoRouteSection::class);
        $m = $schema['$defs']['CsTwoRouteHolder']['properties']['route_map'] ?? [];

        $this->assertArrayHasKey('anyOf', $m, 'a map in a def reached by two routes is still admitted');
        $this->assertSame(['type' => 'array', 'maxItems' => 0], $m['anyOf'][1] ?? null, 'the empty-array branch is present');
    }
}

#[ConfigRoot(root: 'cs13.nested-map', title: 'Nested map section', description: 'A fixture section whose maps live below a $def.')]
class CsNestedMapSection extends ConfigSection
{
    public function __construct(
        #[ConfigKey]
        public bool $enabled,
        #[ConfigKey]
        public CsNestedMapHolder $holder,
    ) {}
}

class CsNestedMapHolder extends BeamData
{
    /**
     * @param  array<string, string>       $required_map
     * @param  array<string, string>|null  $nullable_map
     */
    public function __construct(
        #[MapValues('string')]
        public array $required_map,
        #[MapValues('string')]
        public ?array $nullable_map,
        public CsDeepMapHolder $deeper,
    ) {}
}

class CsDeepMapHolder extends BeamData
{
    /** @param  array<string, string>  $deep_map */
    public function __construct(
        #[MapValues('string')]
        public array $deep_map,
    ) {}
}

// ---- R2 fixtures: a SchemaIdentity nested holder (absolute versioned $id) --------------------------------------------

#[ConfigRoot(root: 'cs13.identity-map', title: 'Identity map section', description: 'A fixture whose nested map lives in a SchemaIdentity $def keyed by absolute id.')]
class CsIdentityMapSection extends ConfigSection
{
    public function __construct(
        #[ConfigKey]
        public bool $enabled,
        #[ConfigKey]
        public CsIdentityMapHolder $identity,
    ) {}
}

class CsIdentityMapHolder extends BeamData implements SchemaIdentity
{
    /**
     * @param  array<string, string>       $id_map
     * @param  array<string, string>|null  $id_nullable_map
     */
    public function __construct(
        #[MapValues('string')]
        public array $id_map,
        #[MapValues('string')]
        public ?array $id_nullable_map,
    ) {}

    public static function schemaName(): string
    {
        return 'cs13/identity-map-holder';
    }

    public static function schemaVersion(): int
    {
        return 1;
    }
}

// ---- R2 fixtures: a section reaching two same-short-name nested classes (the map variant declared first) ------------

#[ConfigRoot(root: 'cs13.collide', title: 'Collide section', description: 'A fixture reaching two Data classes that share one short name, one a map and one not.')]
class CsCollideSection extends ConfigSection
{
    public function __construct(
        #[ConfigKey]
        public bool $enabled,
        #[ConfigKey]
        public \Splicewire\Beam\Tests\Config\CollideMap\CsCollideShared $mapped,
        #[ConfigKey]
        public \Splicewire\Beam\Tests\Config\CollideScalar\CsCollideShared $scalar,
    ) {}
}

// ---- R3 fixtures: ONE class reached by two routes (not a collision) -------------------------------------------------

#[ConfigRoot(root: 'cs13.two-route', title: 'Two-route section', description: 'A fixture reaching ONE Data class through two keys — one class, two routes, not a collision.')]
class CsTwoRouteSection extends ConfigSection
{
    public function __construct(
        #[ConfigKey]
        public bool $enabled,
        #[ConfigKey]
        public CsTwoRouteHolder $first,
        #[ConfigKey]
        public CsTwoRouteHolder $second,
    ) {}
}

class CsTwoRouteHolder extends BeamData
{
    /** @param  array<string, string>  $route_map */
    public function __construct(
        #[MapValues('string')]
        public array $route_map,
    ) {}
}
