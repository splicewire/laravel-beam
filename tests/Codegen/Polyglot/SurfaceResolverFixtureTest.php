<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot;

use PHPUnit\Framework\TestCase;
use Splicewire\Beam\Codegen\Polyglot\Surface\Arg;
use Splicewire\Beam\Codegen\Polyglot\Surface\ArgLocation;
use Splicewire\Beam\Codegen\Polyglot\Surface\BodyKind;
use Splicewire\Beam\Codegen\Polyglot\Surface\DroppedReason;
use Splicewire\Beam\Codegen\Polyglot\Surface\Method;
use Splicewire\Beam\Codegen\Polyglot\Surface\Request;
use Splicewire\Beam\Codegen\Polyglot\Surface\Surface;
use Splicewire\Beam\Codegen\Polyglot\Surface\SurfaceType;
use Splicewire\Beam\Codegen\Polyglot\Surface\TypeKind;
use Splicewire\Beam\Codegen\Polyglot\SurfaceResolver;

/**
 * The surface the resolver describes for the flagship fixture: that it describes all of it, and how much of each
 * shape the two emitters will meet there.
 *
 * Every number is a count over the frozen fixture (`Fixtures/flagship-sdk`), in the unit its message names. A
 * regenerated fixture moves them; a changed resolver that moves them on the same fixture has changed what both
 * emitters write, and this test is where that shows first.
 */
class SurfaceResolverFixtureTest extends TestCase
{
    private static ?Surface $surface = null;

    public function test_the_whole_registry_is_described(): void
    {
        $surface = self::surface();

        $this->assertSame(1, $surface->contract);
        $this->assertSame(
            ['services' => 24, 'requests' => 96, 'methods' => 101, 'types' => 87, 'enums' => 14, 'refusals' => 1, 'untypedFields' => 93, 'droppedParameters' => 7],
            $surface->counts(),
        );
        $this->assertSame(array_keys(FlagshipSdkFixture::options()['domains']), array_map(fn ($service): string => $service->domain, $surface->services));
        $this->assertSame(FlagshipSdkFixture::registered(), array_map(fn (Request $request): string => $request->key, $surface->requests()), 'requests, in registry order');
    }

    public function test_two_resolutions_are_the_same_bytes(): void
    {
        $again = SurfaceResolver::resolve(FlagshipSdkFixture::model(), FlagshipSdkFixture::options());

        $this->assertSame(
            json_encode(self::surface()->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            json_encode($again->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        );
    }

    public function test_what_the_methods_return(): void
    {
        $kinds = [];
        foreach (self::surface()->methods() as $method) {
            $kinds[$method->returns->kind->value] = ($kinds[$method->returns->kind->value] ?? 0) + 1;
        }
        ksort($kinds);

        $this->assertSame(['json' => 30, 'raw' => 29, 'record' => 37, 'recordList' => 4, 'string' => 1], $kinds, 'methods, by what they return');

        $binding = array_values(array_filter(self::surface()->methods(), fn (Method $method): bool => $method->binds !== []));
        $this->assertCount(11, $binding, 'methods that fix an argument');
        foreach (self::surface()->methods() as $method) {
            foreach (array_keys($method->binds) as $bound) {
                $this->assertNotNull($method->request->arg((string) $bound), "{$method->name} fixes [{$bound}], which its request does not take.");
            }
        }
    }

    public function test_what_the_requests_send(): void
    {
        $requests = self::surface()->requests();

        $bodies = [];
        foreach ($requests as $request) {
            $bodies[$request->body->kind->value] = ($bodies[$request->body->kind->value] ?? 0) + 1;
        }
        ksort($bodies);
        $this->assertSame(['collapsed' => 7, 'json' => 33, 'multipart' => 2, 'none' => 54], $bodies, 'requests, by body');

        $where = [];
        $required = [];
        foreach ($requests as $request) {
            foreach ($request->args() as $arg) {
                $where[$arg->location->value] = ($where[$arg->location->value] ?? 0) + 1;
                if ($arg->required) {
                    $required[$arg->location->value] = ($required[$arg->location->value] ?? 0) + 1;
                }
            }
        }
        ksort($where);
        ksort($required);
        $this->assertSame(['body' => 154, 'part' => 8, 'path' => 62, 'query' => 70, 'queryFamily' => 9], $where, 'arguments, by where they are sent');
        $this->assertSame(['body' => 24, 'part' => 2, 'path' => 62], $required, 'required arguments, by where they are sent: the two parts are the files');

        $echoes = [];
        foreach ($requests as $request) {
            foreach ($request->body->echoes() as $member) {
                $echoes[] = "{$request->key} {$member->wire}";
            }
        }
        $this->assertSame(
            ['POST /splice/tower/threads/{id} id', 'POST /splice/tower/threads/{id}/completions id', 'POST /splice/tower/fragments/{id} id'],
            $echoes,
            'body members that repeat a path argument',
        );
    }

    /**
     * A body member, a bind and a file each name an argument; an emitter that follows a name to nothing writes code
     * that does not compile, so the names are checked here once for both.
     */
    public function test_every_name_the_surface_points_with_resolves(): void
    {
        foreach (self::surface()->requests() as $request) {
            $names = array_map(fn (Arg $arg): string => $arg->name, $request->args());
            $this->assertSame($names, array_values(array_unique($names)), "{$request->key} has an argument name twice.");

            $pathNames = array_map(fn (Arg $arg): string => $arg->name, $request->pathArgs);
            $bodyNames = array_map(fn (Arg $arg): string => $arg->name, $request->body->args);
            foreach ($request->body->members as $member) {
                $this->assertContains($member->arg, $member->echo ? $pathNames : $bodyNames, "{$request->key} sends [{$member->wire}] from an argument it does not have.");
            }
            if ($request->body->kind === BodyKind::Multipart) {
                $this->assertSame(TypeKind::File, $request->arg((string) $request->body->fileArg)?->type->kind, "{$request->key} has no file argument.");
            } else {
                $this->assertNull($request->body->fileArg);
            }
            if ($request->body->kind === BodyKind::Collapsed) {
                $this->assertCount(1, $request->body->args, "{$request->key} is collapsed to one argument.");
                $this->assertSame([], $request->body->members);
            }
            preg_match_all('/\{([^{}]+)\}/', $request->path, $placeholders);
            $this->assertSame($placeholders[1], array_map(fn (Arg $arg): string => $arg->wire, $request->pathArgs), "{$request->key} takes its path arguments in path order.");
        }
    }

    public function test_the_query_parameters_php_leaves_out_are_listed(): void
    {
        $dropped = [];
        foreach (self::surface()->requests() as $request) {
            foreach ($request->dropped as $parameter) {
                $dropped[$request->key] = [$parameter->wire, $parameter->reason];
            }
        }

        $this->assertSame(array_fill_keys([
            'GET /beam/taxonomy/tags',
            'GET /api/v1/entity-governance-rules',
            'GET /api/v1/entity-section-revisions',
            'GET /api/v1/entity-evidence',
            'GET /api/v1/entity-obligations',
            'GET /api/v1/entity-registrations',
            'GET /api/v1/entity-assessments',
        ], ['per_page', DroppedReason::NameTaken]), $dropped);
    }

    public function test_the_query_families(): void
    {
        $families = [];
        foreach (self::surface()->requests() as $request) {
            foreach ($request->queryArgs as $arg) {
                if ($arg->location === ArgLocation::QueryFamily) {
                    $families[$request->key] = [$arg->name, $arg->wire, $arg->type->describe(), $arg->facets];
                    $sorted = $arg->facets;
                    sort($sorted);
                    $this->assertSame($sorted, $arg->facets, "{$request->key} lists its facets in order.");
                }
            }
        }

        $this->assertCount(9, $families, 'requests with a query family');
        $this->assertSame(['filter', 'filter', 'map<string>', ['entityId', 'section']], $families['GET /api/v1/entity-section-revisions']);
        $this->assertSame(['filter', 'filter', 'map<string>', ['id', 'name', 'silos', 'tags']], $families['GET /api/context-scopes']);
    }

    /**
     * Component names that carry a content hash keep its first eight digits only where the model has another
     * component of that short name, whether or not this client reaches it: a name must not change because a host
     * registered one more operation.
     */
    public function test_type_names(): void
    {
        $surface = self::surface();
        $model = FlagshipSdkFixture::model();

        $short = [];
        foreach ([...$model['records'], ...$model['enums'], ...$model['aliases']] as $component) {
            $name = preg_replace('/__[0-9a-f]{64}$/', '', $component['name']);
            $short[$name] = ($short[$name] ?? 0) + 1;
        }

        $kept = 0;
        $shortened = 0;
        $folded = [];
        foreach ([...$surface->types, ...$surface->enums] as $type) {
            $folded[] = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $type->name));
            if (preg_match('/^(.+)__([0-9a-f]{64})$/', $type->source, $m) !== 1) {
                $this->assertSame($type->source, $type->name);

                continue;
            }
            if ($short[$m[1]] > 1) {
                $kept++;
                $this->assertSame($m[1].'_'.substr($m[2], 0, 8), $type->name);
            } else {
                $shortened++;
                $this->assertSame($m[1], $type->name);
            }
        }

        $this->assertSame([25, 25], [$kept, $shortened], 'reached components with a content hash: those that keep eight digits, those that lose it');
        $this->assertSame($folded, array_values(array_unique($folded)), 'type names, once Go or Rust has cased them');
        $this->assertSame(['AugmentationErrorData_cfe0392f'], $surface->refusals);
    }

    public function test_fields(): void
    {
        $fields = 0;
        $untyped = [];
        $boxed = 0;
        $names = array_flip(array_map(fn ($type): string => $type->name, [...self::surface()->types, ...self::surface()->enums]));
        foreach (self::surface()->types as $type) {
            foreach ($type->fields as $field) {
                $fields++;
                if ($field->type->holds(TypeKind::Json)) {
                    $untyped[$field->type->required()->describe()] = ($untyped[$field->type->required()->describe()] ?? 0) + 1;
                }
                for ($node = $field->type; $node instanceof SurfaceType; $node = $node->inner) {
                    $boxed += $node->boxed ? 1 : 0;
                    if ($node->name !== null) {
                        $this->assertArrayHasKey($node->name, $names, "{$type->name}.{$field->name} is of a type the surface does not have.");
                    }
                }
            }
        }
        ksort($untyped);

        $this->assertSame(567, $fields, 'fields of the 87 record types');
        $this->assertSame(['json' => 3, 'list<json>' => 89, 'map<list<json>>' => 1], $untyped, 'fields with no declared shape, by type');
        $this->assertSame(0, $boxed, 'fields boxed to close a reference cycle');
    }

    private static function surface(): Surface
    {
        return self::$surface ??= SurfaceResolver::resolve(FlagshipSdkFixture::model(), FlagshipSdkFixture::options());
    }
}
