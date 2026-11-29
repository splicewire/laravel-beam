<?php

namespace Splicewire\Beam\Config;

use ReflectionClass;
use RuntimeException;
use Schemastud\DataSchemas\Attributes\MapValues;
use Schemastud\DataSchemas\Generators\Generator;
use Splicewire\Beam\Config\Attributes\ConfigKey;
use Splicewire\Beam\Config\Attributes\ConfigOpaque;

/**
 * A Config Section's JSON Schema (ADR-0245), generated through the host's CONFIGURED data-schemas generator, the
 * one `schemas:generate` runs, so titles, descriptions, enums, ranges and `x-widget` controls come from the same
 * attributes every other Data class uses.
 *
 * Two things the generic generator cannot know are added here:
 *
 * - **The root's shape.** A map-shaped root (`entries:`) is `{type: object, additionalProperties: <entry>}`. PHP
 *   cannot type a map whose keys a host chooses as properties, and the section class declares none.
 * - **Ladder behaviour.** Each declared key carries `x-beam-config: {ceiling, effect, secret, merge}` (and `env`
 *   when declared, `opaque` for a `#[ConfigOpaque]` key), the vocabulary a Config area and a validator read without
 *   loading PHP.
 *
 * The committed copy is written by `splicewire:beam:config:schemas` and compared, never written, by
 * {@see self::drift()}.
 */
class ConfigSectionSchema
{
    public const KEYWORD = 'x-beam-config';

    public function __construct(private Generator $generator) {}

    /**
     * @param  class-string<ConfigSection>  $section
     * @return array<string, mixed>
     */
    public function for(string $section): array
    {
        $declaration = $section::declaration();
        $keys = $this->annotated($this->generator->generate(new ReflectionClass($section::keyClass())), $section::keyClass());

        $defs = $keys['$defs'] ?? null;
        unset($keys['$schema'], $keys['$id'], $keys['$defs']);

        if ($declaration->entries !== null) {
            unset($keys['title']);
            $body = ['type' => 'object', 'additionalProperties' => $keys];
        } else {
            unset($keys['title'], $keys['description']);
            $body = $keys;
        }

        return array_filter([
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            '$id' => self::id($declaration->root),
            'title' => $declaration->title,
            'description' => $declaration->description !== '' ? $declaration->description : null,
            ...$body,
            '$defs' => $defs,
            self::KEYWORD.'-root' => $declaration->root,
        ], fn (mixed $value): bool => $value !== null);
    }

    public static function id(string $root): string
    {
        return 'config-sections/'.$root;
    }

    /** The committed file for a root, under the host's schema directory. */
    public static function path(string $root, ?string $directory = null): string
    {
        return rtrim($directory ?? resource_path('schemas/config-sections'), '/').'/'.$root.'.schema.json';
    }

    /** @param array<string, mixed> $schema */
    public static function encode(array $schema): string
    {
        return json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * Each registered section whose committed schema is missing or differs from a fresh generation, by root,
     * with the reason. Reads only; the verification test and `--check` both stand on this.
     *
     * @param  list<RegisteredConfigSection>  $sections
     * @return array<string, string>
     */
    public function drift(array $sections, ?string $directory = null): array
    {
        $drift = [];

        foreach ($sections as $registered) {
            $path = self::path($registered->root(), $directory);

            if (! is_file($path)) {
                $drift[$registered->root()] = "missing: {$path}";

                continue;
            }

            if (file_get_contents($path) !== self::encode($this->for($registered->section))) {
                $drift[$registered->root()] = "stale: {$path}";
            }
        }

        return $drift;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  class-string  $class
     * @return array<string, mixed>
     */
    private function annotated(array $schema, string $class): array
    {
        // Wire name => [PHP property, Spatie declaration]. The generator keyed the document on the WIRE name — for a
        // `#[MapName]` key the OUTPUT mapped name, the axis `for()` generates on (default, non-request mode). Resolved
        // through the one shared wire-name source, so coverage, the schema and the emitter can never disagree about
        // what a key is called (ticket 13, Part 2, condition 2).
        $byWire = ConfigWireNames::map($class);

        $required = array_values(array_filter(
            $schema['required'] ?? [],
            static fn (mixed $name): bool => is_string($name),
        ));

        foreach (array_keys($schema['properties'] ?? []) as $name) {
            // A JSON property name is a string; an integer key here names no PHP property.
            if (! is_string($name) || ! isset($byWire[$name])) {
                continue;
            }

            [$property, $spatie] = $byWire[$name];

            // Part 4 (Option B). `for()` generates in the default (non-request) mode, where the generator marks every
            // promoted property required — `isRequired()` exempts only `Optional`/`Lazy`, not a plain nullable or a
            // defaulted one. A Config area must not demand a key the package leaves nullable or defaulted, so its wire
            // name is pruned from `required`. Nullability is read off the type; the default is asked of Spatie, since
            // raw reflection answers `false` for a promoted parameter's default (the common case).
            if (($property->getType()?->allowsNull() ?? false) || ($spatie?->hasDefaultValue ?? false)) {
                $required = array_values(array_filter($required, static fn (string $required): bool => $required !== $name));
            }

            // Part 4 (Option B, second shape). A `#[MapValues]` map with no entries is PHP `[]`, which JSON-encodes as
            // an array, not an object, and fails the map's `type: object`. Admit the empty array alongside the object
            // so the package default and a host that clears the map both validate — the anyOf coord accepted. Detected
            // by the property's MapValues declaration, not additionalProperties: configured generators can emit
            // inline records with either boolean or schema-valued additionalProperties.
            $property_schema = $schema['properties'][$name];

            if (in_array('object', (array) ($property_schema['type'] ?? []), true) && $property->getAttributes(MapValues::class) !== []) {
                $schema['properties'][$name] = ['anyOf' => [$property_schema, ['type' => 'array', 'maxItems' => 0]]];
            }

            $attribute = $property->getAttributes(ConfigKey::class)[0] ?? null;
            $key = $attribute?->newInstance() ?? new ConfigKey;

            // Attached at the property level, beside `anyOf` when the map carries one, never inside a branch — where
            // every reader of the keyword looks for it (the Part 4 anyOf reader audit, LANE-B-2330).
            $schema['properties'][$name][self::KEYWORD] = array_filter([
                'ceiling' => $key->ceiling->value,
                'effect' => $key->effect->value,
                'secret' => $key->secret,
                'merge' => $key->merge->value,
                'env' => $key->env,
                // Only an opaque key carries it, so no other committed schema changes (ticket 06).
                'opaque' => $property->getAttributes(ConfigOpaque::class) === [] ? null : true,
            ], fn (mixed $value): bool => $value !== null);
        }

        if ($required === []) {
            unset($schema['required']);
        } else {
            $schema['required'] = $required;
        }

        // The same empty-array admission, carried down the Data graph into every `$def`. The loop above reaches only
        // the section's own top-level keys; a `#[MapValues]` map nested in a Data class (at any depth) kept the bare
        // `type: object` and rejected its own empty default. Only the admission is carried down — not the top-level
        // `required` pruning (a nested object merges `replace`, so a provided object is complete) and not the
        // `x-beam-config` keyword (it belongs to a declared key, never a nested property), so no other committed
        // schema changes shape (cs13 W5 U1).
        $this->admitNestedMaps($schema, $class);

        return $schema;
    }

    /**
     * Carry the empty-array admission down the Data graph into every `$def`. Each nested class is resolved to the def
     * the generator ACTUALLY emitted by following the parent property's `$ref` — a class implementing SchemaIdentity is
     * keyed by its absolute versioned `$id` and ref'd by that id, never `#/$defs/<short>`, so a short-name lookup would
     * miss it. Each def resolves to exactly ONE class: a def two DIFFERENT classes reach is a short-name collision the
     * generator produced, which {@see self::collectDefs()} refuses loudly rather than guess which class's shape the
     * def should take. A single class reached by more than one route is not a collision — it resolves to one def.
     *
     * @param  array<string, mixed>  $schema  mutated in place: entries under `$defs` gain the admission
     * @param  class-string  $class
     */
    private function admitNestedMaps(array &$schema, string $class): void
    {
        $classByDef = [];
        $this->collectDefs($schema, $class, $schema, $classByDef, []);
        $this->admitCollectedMaps($schema, $classByDef);
    }

    /**
     * Walk the Data graph from $class — paired with the schema node that describes it — and record the one class the
     * generator ref'd to each `$def`, reading the def key from each property's actual `$ref` (never a reconstructed
     * short name). A class is reached through the one nested Data member of a property, a `#[MapValues(Entry::class)]`
     * map's entry, or a `#[DataCollectionOf(Entry::class)]` list's entry — the edges {@see ConfigDataTypes} reads, the
     * same source {@see ConfigSectionCoverage} walks. `$seen` (by value, keyed by class-string) terminates a cycle
     * while still reaching a second class that shares a short name. When two DIFFERENT classes resolve to one def, the
     * generator has collapsed them onto a single short-name def; this refuses it {@see self::shortNameCollision()}.
     * Re-reaching the SAME class (one class, more than one route) resolves to the same def and is left as is.
     *
     * @param  array<string, mixed>  $root  the whole schema; its `$defs` are the def lookup
     * @param  class-string  $class
     * @param  array<string, mixed>  $node  the schema node whose `properties` describe $class
     * @param  array<string, class-string>  $classByDef  def key => the one class resolving there, by `$ref`
     * @param  array<class-string, true>  $seen
     */
    private function collectDefs(array $root, string $class, array $node, array &$classByDef, array $seen): void
    {
        if (isset($seen[$class])) {
            return;
        }

        $seen[$class] = true;
        $properties = is_array($node['properties'] ?? null) ? $node['properties'] : [];

        foreach (ConfigWireNames::map($class) as $wire => [$property]) {
            $nested = ConfigDataTypes::single($property)
                ?? ConfigDataTypes::mapEntry($property)
                ?? ConfigDataTypes::listEntry($property);

            if ($nested === null || ! is_string($wire) || ! is_array($properties[$wire] ?? null)) {
                continue;
            }

            $def = $this->defKeyFor($root, $properties[$wire]);

            if ($def === null) {
                continue;
            }

            if (isset($classByDef[$def]) && $classByDef[$def] !== $nested) {
                throw $this->shortNameCollision($def, $classByDef[$def], $nested);
            }

            $classByDef[$def] = $nested;
            $this->collectDefs($root, $nested, $root['$defs'][$def], $classByDef, $seen);
        }
    }

    /**
     * The `$defs` key the generator stored the class behind this property under, read from the property's own `$ref`:
     * `#/$defs/<short>` strips (JSON-pointer-unescaped) to `<short>`; an absolute versioned `$id` IS the key, since
     * `$defs` is keyed by that `$id`. Null when the property carries no `$ref`, or the ref names no known def.
     *
     * @param  array<string, mixed>  $root
     * @param  array<string, mixed>  $property
     */
    private function defKeyFor(array $root, array $property): ?string
    {
        $ref = $this->firstRef($property);

        if ($ref === null) {
            return null;
        }

        $prefix = '#/$defs/';
        $key = str_starts_with($ref, $prefix)
            ? str_replace(['~1', '~0'], ['/', '~'], rawurldecode(substr($ref, strlen($prefix))))
            : $ref;

        return is_array($root['$defs'][$key] ?? null) ? $key : null;
    }

    /**
     * The first `$ref` reachable in a property's schema fragment — directly, or inside an `anyOf`/`oneOf`/`allOf` arm
     * (a nullable or union wrapper), a map's `additionalProperties`, or a list's `items`. A config property resolves
     * to at most one nested Data class {@see ConfigDataTypes}, so at most one data `$ref` is reachable.
     *
     * @param  array<string, mixed>  $fragment
     */
    private function firstRef(array $fragment): ?string
    {
        if (isset($fragment['$ref']) && is_string($fragment['$ref'])) {
            return $fragment['$ref'];
        }

        foreach (['anyOf', 'oneOf', 'allOf'] as $combiner) {
            foreach ((array) ($fragment[$combiner] ?? []) as $arm) {
                if (is_array($arm) && ($ref = $this->firstRef($arm)) !== null) {
                    return $ref;
                }
            }
        }

        foreach (['additionalProperties', 'items'] as $child) {
            if (is_array($fragment[$child] ?? null) && ($ref = $this->firstRef($fragment[$child])) !== null) {
                return $ref;
            }
        }

        return null;
    }

    /**
     * Apply the empty-array admission to each collected `$def`, using the one class resolving there (a collision would
     * have thrown, so there is never a second class to reconcile). For each `#[MapValues]` map that class declares, its
     * def property — keyed by the same wire name — gains the admission when it still carries a `type: object` (so an
     * earlier wrap is not doubled). A non-map property is left exactly as the generator wrote it. This mirrors the
     * top-level loop in {@see self::annotated()}, one level down.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<string, class-string>  $classByDef
     */
    private function admitCollectedMaps(array &$schema, array $classByDef): void
    {
        foreach ($classByDef as $def => $class) {
            if (! isset($schema['$defs'][$def]['properties']) || ! is_array($schema['$defs'][$def]['properties'])) {
                continue;
            }

            foreach (ConfigWireNames::map($class) as $wire => [$property]) {
                if (! is_string($wire) || ! is_array($schema['$defs'][$def]['properties'][$wire] ?? null)) {
                    continue;
                }

                if ($property->getAttributes(MapValues::class) === []) {
                    continue;
                }

                $property_schema = $schema['$defs'][$def]['properties'][$wire];

                if (in_array('object', (array) ($property_schema['type'] ?? []), true)) {
                    $schema['$defs'][$def]['properties'][$wire] = ['anyOf' => [$property_schema, ['type' => 'array', 'maxItems' => 0]]];
                }
            }
        }
    }

    /**
     * The generator keys an ordinary (non-SchemaIdentity) nested Data class's `$def` by its SHORT NAME, so two reachable
     * classes that share a short name collapse onto one def. The empty-map admission cannot tell which class such a def
     * belongs to, so this refuses loudly instead of guessing — naming both class-strings and the shared def key, and the
     * two ways to separate them (root ruling f045ebb0, cs13 W5 U1).
     *
     * @param  class-string  $first   the class already resolved to $def
     * @param  class-string  $second  the different class that also resolves to $def
     */
    private function shortNameCollision(string $def, string $first, string $second): RuntimeException
    {
        return new RuntimeException(sprintf(
            'Config Section schema: the classes `%s` and `%s` both resolve to one `$def` `%s`. The data-schemas '
            .'generator keys an ordinary nested Data class by its short name, so two classes with the same short '
            .'name share a single def and the empty-map admission cannot tell which class it belongs to. Rename one '
            .'class, or give one a SchemaIdentity (a schemaName and schemaVersion) so the generator keys it by an '
            .'absolute $id instead.',
            $first,
            $second,
            $def,
        ));
    }
}
