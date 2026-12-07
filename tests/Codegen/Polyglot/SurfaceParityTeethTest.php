<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Splicewire\Beam\Codegen\Polyglot\Parity\PhpClientReader;
use Splicewire\Beam\Codegen\Polyglot\Parity\SurfaceParity;
use Splicewire\Beam\Codegen\Polyglot\SurfaceResolver;
use Splicewire\Beam\Tests\Codegen\Polyglot\PolyglotModel as M;

/**
 * The comparison, with the PHP generator itself on the other side.
 *
 * A small model that uses every hint the resolver reads goes through the resolver and through the real
 * `SplicewireClientGenerator`. Given the same model and options the two agree. Then the PHP side alone is given one
 * changed option or one changed model member, and the comparison must name what moved: a rule the resolver copies
 * from the PHP generator is only known to be copied if the comparison fails when the two are fed differently.
 *
 * The last tests state what the comparison does not read, so that an empty list is not taken for more than it is.
 */
class SurfaceParityTeethTest extends TestCase
{
    public function test_the_same_model_and_options_agree(): void
    {
        [$model, $options] = ThingsKit::kit();
        $surface = SurfaceResolver::resolve($model, $options);

        $this->assertSame([], SurfaceParity::differences($surface, PhpClientReader::read(M::generate($model, $options))));
        $this->assertSame(
            ['services' => 2, 'requests' => 10, 'methods' => 11, 'types' => 2, 'enums' => 0, 'refusals' => 1, 'untypedFields' => 0, 'droppedParameters' => 1],
            $surface->counts(),
            'what the agreement is over: the constructed model, in the units counts() names',
        );
    }

    /**
     * @param  Closure(array<string, mixed>, array<string, mixed>): array{0: array<string, mixed>, 1: array<string, mixed>}  $change
     * @param  list<string>  $differences
     */
    #[DataProvider('changes')]
    public function test_one_thing_changed_for_php_alone_is_named(Closure $change, array $differences): void
    {
        [$model, $options] = ThingsKit::kit();
        [$changedModel, $changedOptions] = $change($model, $options);
        $this->assertNotSame([$model, $options], [$changedModel, $changedOptions], 'The case changes nothing.');

        $this->assertSame(
            $differences,
            SurfaceParity::differences(SurfaceResolver::resolve($model, $options), PhpClientReader::read(M::generate($changedModel, $changedOptions))),
        );
    }

    /**
     * @return array<string, array{0: Closure, 1: list<string>}>
     */
    public static function changes(): array
    {
        $option = fn (string $key, Closure $edit): Closure => function (array $model, array $options) use ($key, $edit): array {
            $options['requests'][$key] = $edit($options['requests'][$key] ?? []);

            return [$model, $options];
        };
        $operation = fn (string $key, Closure $edit): Closure => function (array $model, array $options) use ($key, $edit): array {
            $at = ThingsKit::at($model, $key);
            $model['operations'][$at] = $edit($model['operations'][$at]);

            return [$model, $options];
        };
        $without = function (array $hint, string ...$path): array {
            $last = array_pop($path);
            $node = &$hint;
            foreach ($path as $step) {
                $node = &$node[$step];
            }
            unset($node[$last]);

            return $hint;
        };
        $field = fn (string $wire, Closure $edit): Closure => function (array $op) use ($wire, $edit): array {
            foreach ($op['body']['fields'] as $i => $member) {
                if ($member['name'] === $wire) {
                    $op['body']['fields'][$i] = $edit($member);
                }
            }

            return $op;
        };
        $param = fn (string $name, Closure $edit): Closure => function (array $op) use ($name, $edit): array {
            foreach ($op['params'] as $i => $member) {
                if ($member['name'] === $name) {
                    $op['params'][$i] = $edit($member);
                }
            }

            return $op;
        };
        $rename = fn (string $to): Closure => fn (array $member): array => ['name' => $to] + $member;
        $retype = fn (array $type): Closure => fn (array $member): array => ['type' => $type] + $member;
        $string = ['kind' => 'primitive', 'primitive' => 'string'];
        $int = ['kind' => 'primitive', 'primitive' => 'int'];

        $list = '[Things/ListThing (GET /things)]';
        $get = '[Things/GetThing (GET /things/{id})]';
        $create = '[Things/CreateThing (POST /things)]';
        $publish = '[Things/PublishThing (POST /things/{id}/publish)]';
        $import = '[Things/ImportThing (POST /things/{id}/import)]';
        $export = '[Things/ExportThing (GET /things/{id}/export)]';
        $upload = '[Uploads/CreateUpload (POST /uploads)]';

        return [
            // Options the host writes.
            'pathParams' => [
                $option('GET /things/{id}', fn (array $hint): array => $without($hint, 'pathParams')),
                self::EXPECTED['pathParams'],
            ],
            'collapseBody' => [
                $option('POST /things/{id}/import', fn (array $hint): array => $without($hint, 'collapseBody')),
                self::EXPECTED['collapseBody'],
            ],
            'resource.raw' => [
                $option('DELETE /things/{id}', fn (array $hint): array => array_replace_recursive($hint, ['resource' => ['raw' => 'remove']])),
                self::EXPECTED['resource.raw'],
            ],
            'resource.typed' => [
                $option('GET /things', fn (array $hint): array => array_replace_recursive($hint, ['resource' => ['typed' => 'all']])),
                self::EXPECTED['resource.typed'],
            ],
            'resource.parameters' => [
                $option('POST /things/{id}/publish', fn (array $hint): array => $without($hint, 'resource', 'parameters')),
                self::EXPECTED['resource.parameters'],
            ],
            'resource.bind, another value' => [
                $option('POST /things/{id}/publish', fn (array $hint): array => array_replace_recursive($hint, ['resource' => ['bind' => ['async' => false]]])),
                self::EXPECTED['resource.bind, another value'],
            ],
            'resource.bind, gone' => [
                $option('POST /things/{id}/publish', fn (array $hint): array => $without($hint, 'resource', 'bind')),
                self::EXPECTED['resource.bind, gone'],
            ],
            'resource.variants' => [
                $option('POST /things/{id}/publish', fn (array $hint): array => $without($hint, 'resource', 'variants')),
                self::EXPECTED['resource.variants'],
            ],
            'resource.result.path' => [
                $option('GET /things/{id}/export', fn (array $hint): array => array_replace_recursive($hint, ['resource' => ['result' => ['path' => 'data.href']]])),
                self::EXPECTED['resource.result.path'],
            ],
            'resource.result.required' => [
                $option('POST /things/{id}/import', fn (array $hint): array => array_replace_recursive($hint, ['resource' => ['result' => ['required' => ['id', 'name']]]])),
                self::EXPECTED['resource.result.required'],
            ],
            'resource.result.type' => [
                $option('GET /things/{id}/export', fn (array $hint): array => array_replace_recursive($hint, ['resource' => ['result' => ['type' => 'array']]])),
                self::EXPECTED['resource.result.type'],
            ],
            'resource.typed and its result, gone' => [
                $option('GET /things/{id}/export', fn (array $hint): array => $without($without($hint, 'resource', 'result'), 'resource', 'typed')),
                self::EXPECTED['resource.typed and its result, gone'],
            ],
            'an operation registered for PHP alone' => [
                function (array $model, array $options): array {
                    $options['domains']['Things'][] = 'GET /things/{id}/history';

                    return [$model, $options];
                },
                self::EXPECTED['an operation registered for PHP alone'],
            ],
            'an operation registered in another service' => [
                function (array $model, array $options): array {
                    $options['domains']['Uploads'][] = array_pop($options['domains']['Things']);

                    return [$model, $options];
                },
                self::EXPECTED['an operation registered in another service'],
            ],

            // Members of the model.
            'a declared default, another value' => [
                $operation('GET /things', fn (array $op): array => array_replace_recursive($op, ['meta' => ['parameterDefaults' => ['page' => 2]]])),
                self::EXPECTED['a declared default, another value'],
            ],
            'a declared default, gone' => [
                $operation('GET /things/{id}/export', fn (array $op): array => $without($op, 'meta', 'parameterDefaults')),
                self::EXPECTED['a declared default, gone'],
            ],
            'an optional body member made required' => [
                $operation('POST /things', $field('note', $retype($string))),
                self::EXPECTED['an optional body member made required'],
            ],
            'a body member renamed' => [
                $operation('POST /things', $field('note', $rename('notes'))),
                self::EXPECTED['a body member renamed'],
            ],
            'the type of a body member' => [
                $operation('POST /things', $field('weight', $retype(['kind' => 'optional', 'inner' => $string]))),
                self::EXPECTED['the type of a body member'],
            ],
            'the type of a query parameter' => [
                $operation('GET /things', $param('page', $retype(['kind' => 'optional', 'inner' => $string]))),
                self::EXPECTED['the type of a query parameter'],
            ],
            'a query parameter renamed' => [
                $operation('GET /things', function (array $op): array {
                    $op['params'][0]['name'] = 'query';
                    $op['meta']['parameterLocations'][0]['name'] = 'query';

                    return $op;
                }),
                self::EXPECTED['a query parameter renamed'],
            ],
            'the type of a path argument' => [
                $operation('GET /things/{id}', $param('id', $retype($int))),
                self::EXPECTED['the type of a path argument'],
            ],
            'the body member that repeats a path argument, gone' => [
                $operation('POST /things/{id}', function (array $op): array {
                    $op['body']['fields'] = array_values(array_filter($op['body']['fields'], fn (array $member): bool => $member['name'] !== 'id'));

                    return $op;
                }),
                self::EXPECTED['the body member that repeats a path argument, gone'],
            ],
            'the parameter whose name another needed, gone' => [
                $operation('GET /things', function (array $op): array {
                    $keep = fn (array $member): bool => $member['name'] !== 'perPage';
                    $op['params'] = array_values(array_filter($op['params'], $keep));
                    $op['meta']['parameterLocations'] = array_values(array_filter($op['meta']['parameterLocations'], $keep));

                    return $op;
                }),
                self::EXPECTED['the parameter whose name another needed, gone'],
            ],
            'the prefix of a query family' => [
                $operation('GET /things', function (array $op): array {
                    foreach (['params', 'meta.parameterLocations'] as $where) {
                        $list = $where === 'params' ? $op['params'] : $op['meta']['parameterLocations'];
                        foreach ($list as $i => $member) {
                            $list[$i]['name'] = str_replace('filter[', 'where[', $member['name']);
                        }
                        $where === 'params' ? $op['params'] = $list : $op['meta']['parameterLocations'] = $list;
                    }

                    return $op;
                }),
                self::EXPECTED['the prefix of a query family'],
            ],
            'a list returned as one' => [
                $operation('GET /things', fn (array $op): array => $without($op, 'returnsMany')),
                self::EXPECTED['a list returned as one'],
            ],
            'one returned as a list' => [
                $operation('GET /things/{id}', fn (array $op): array => ['returnsMany' => true] + $op),
                self::EXPECTED['one returned as a list'],
            ],
            'which part is the file' => [
                $operation('POST /uploads', fn (array $op): array => array_replace_recursive($op, ['meta' => ['multipartFile' => 'title']])),
                self::EXPECTED['which part is the file'],
            ],
            'a multipart body sent as JSON' => [
                $operation('POST /uploads', function (array $op) use ($without): array {
                    $op = $without($without($op, 'meta', 'multipart'), 'meta', 'multipartFile');
                    $op['meta']['requestContent'] = [M::JSON];

                    return $op;
                }),
                self::EXPECTED['a multipart body sent as JSON'],
            ],
            'the members that mark a refusal' => [
                $operation('POST /things', fn (array $op): array => array_replace($op, ['meta' => array_replace($op['meta'], ['errors' => ['422' => ['ref' => 'ThingError', 'required' => ['code']]]])])),
                self::EXPECTED['the members that mark a refusal'],
            ],
            'the status of a refusal' => [
                $operation('POST /things', fn (array $op): array => array_replace($op, ['meta' => array_replace($op['meta'], ['errors' => ['409' => ['ref' => 'ThingError', 'required' => ['code', 'detail']]]])])),
                self::EXPECTED['the status of a refusal'],
            ],
            'a refusal no longer declared' => [
                $operation('POST /things', fn (array $op): array => $without($op, 'meta', 'errors')),
                self::EXPECTED['a refusal no longer declared'],
            ],
        ];
    }

    /**
     * The lines each case must come back as: read once from a run, each checked against the change that makes it, and
     * kept here whole so that a comparison that starts saying less, or more, fails.
     */
    private const EXPECTED = [
        'pathParams' => [
            '[Things/GetThing (GET /things/{id})] The argument 0 is [thingId] in the surface and [id] in PHP.',
            '[Things::get (GET /things/{id})] The surface names the argument [thingId] and this PHP method takes it as [id].',
        ],
        'collapseBody' => [
            '[Things/ImportThing (POST /things/{id}/import)] The surface has the arguments [id, payload] and the PHP constructor has [id, source, rows].',
        ],
        'resource.raw' => [
            '[Things::deleteThing (DELETE /things/{id})] The method is named [deleteThing] in the surface and [remove] in PHP.',
        ],
        'resource.typed' => [
            '[Things::list (GET /things)] The method is named [list] in the surface and [all] in PHP.',
        ],
        'resource.parameters' => [
            '[Things/PublishThing (POST /things/{id}/publish)] The argument 0 is [thing] in the surface and [id] in PHP.',
            '[Things::publish (POST /things/{id}/publish)] The surface names the argument [thing] and this PHP method takes it as [id].',
        ],
        'resource.bind, another value' => [
            '[Things::publish (POST /things/{id}/publish)] The method fixes {"async":true} in the surface and {"async":false} in PHP.',
        ],
        'resource.bind, gone' => [
            '[Things::publish (POST /things/{id}/publish)] The method fixes {"async":true} in the surface and {} in PHP.',
        ],
        'resource.variants' => [
            '[Things/PublishThing (POST /things/{id}/publish)] The surface has the methods [publish, publishNow] and the PHP resource sends it with [publish].',
        ],
        'resource.result.path' => [
            '[Things::exportUrl (GET /things/{id}/export)] The projection is {"type":"string","path":"data.url","required":[]} in the surface and {"type":"string","path":"data.href","required":[]} in PHP.',
        ],
        'resource.result.required' => [
            '[Things::import (POST /things/{id}/import)] The projection is {"type":"array","path":"data","required":["id"]} in the surface and {"type":"array","path":"data","required":["id","name"]} in PHP.',
        ],
        'resource.result.type' => [
            '[Things::exportUrl (GET /things/{id}/export)] The projection is {"type":"string","path":"data.url","required":[]} in the surface and {"type":"array","path":"data.url","required":[]} in PHP.',
        ],
        'resource.typed and its result, gone' => [
            '[Things::exportUrl (GET /things/{id}/export)] The method is named [exportUrl] in the surface and [exportThing] in PHP.',
            '[Things::exportUrl (GET /things/{id}/export)] The surface projects the JSON body and PHP does not.',
        ],
        'an operation registered for PHP alone' => [
            '[Things] The PHP client has the request class [HistoryThing] and the surface has no request of that name.',
            '[Things] The PHP resource method [historyThing] sends [Things/HistoryThing], which is not a request of this service in the surface.',
        ],
        'an operation registered in another service' => [
            '[Things] The surface has the request [DeleteThing] (DELETE /things/{id}) and the PHP client has no such request class.',
            '[Uploads] The PHP client has the request class [DeleteThing] and the surface has no request of that name.',
            '[Uploads] The PHP resource method [deleteThing] sends [Uploads/DeleteThing], which is not a request of this service in the surface.',
        ],
        'a declared default, another value' => [
            '[Things/ListThing (GET /things)] The argument 1 [page] is 1 when unset in the surface and 2 in PHP.',
        ],
        'a declared default, gone' => [
            '[Things/ExportThing (GET /things/{id}/export)] The argument 1 [format] is "html" when unset in the surface and null in PHP.',
        ],
        'an optional body member made required' => [
            '[Things/CreateThing (POST /things)] The argument 1 [note] is optional in the surface and required in PHP.',
        ],
        'a body member renamed' => [
            '[Things/CreateThing (POST /things)] The argument 1 is [note] in the surface and [notes] in PHP.',
            '[Things/CreateThing (POST /things)] The body members are [name from name, note from notes, tags from tags, weight from weight] in the surface and [name from name, notes from notes, tags from tags, weight from weight] in PHP.',
            '[Things::create (POST /things)] The surface names the argument [note] and this PHP method takes it as [notes].',
        ],
        'the type of a body member' => [
            '[Things/CreateThing (POST /things)] The argument 3 [weight] is int in the surface, which PHP would type as int; the PHP constructor types it as ?string.',
        ],
        'the type of a query parameter' => [
            '[Things/ListThing (GET /things)] The argument 1 [page] is int in the surface, which PHP would type as int; the PHP constructor types it as ?string.',
        ],
        'a query parameter renamed' => [
            '[Things/ListThing (GET /things)] The argument 0 is [q] in the surface and [query] in PHP.',
            '[Things/ListThing (GET /things)] The query parameters are {"q":"query","page":"page","perPage":"perPage","archived":"archived"} in the surface and {"query":"query","page":"page","perPage":"perPage","archived":"archived"} in PHP.',
            '[Things::list (GET /things)] The surface names the argument [q] and this PHP method takes it as [query].',
        ],
        'the type of a path argument' => [
            '[Things/GetThing (GET /things/{id})] The argument 0 [thingId] is string in the surface, which PHP would type as string; the PHP constructor types it as int.',
        ],
        'the body member that repeats a path argument, gone' => [
            '[Things/UpdateThing (POST /things/{id})] The body members are [id from id, name from name] in the surface and [name from name] in PHP.',
        ],
        'the parameter whose name another needed, gone' => [
            '[Things/ListThing (GET /things)] The query parameters are {"q":"q","page":"page","perPage":"perPage","archived":"archived"} in the surface and {"q":"q","page":"page","per_page":"perPage","archived":"archived"} in PHP.',
            '[Things/ListThing (GET /things)] The surface lists [per_page] as a parameter PHP does not send, and PHP sends it.',
        ],
        'the prefix of a query family' => [
            '[Things/ListThing (GET /things)] The argument 4 is [filter] in the surface and [where] in PHP.',
            '[Things/ListThing (GET /things)] The query families are {"filter":"where"} in the surface and {"where":"where"} in PHP.',
            '[Things::list (GET /things)] The surface names the argument [filter] and this PHP method takes it as [where].',
        ],
        'a list returned as one' => [
            '[Things::list (GET /things)] The surface returns recordList and PHP reads one object.',
        ],
        'one returned as a list' => [
            '[Things::get (GET /things/{id})] The surface returns record and PHP reads a list.',
        ],
        'which part is the file' => [
            '[Uploads/CreateUpload (POST /uploads)] The argument 0 [file] is file in the surface, which PHP would type as mixed; the PHP constructor types it as string.',
            '[Uploads/CreateUpload (POST /uploads)] The argument 1 [title] is optional in the surface and required in PHP.',
            '[Uploads/CreateUpload (POST /uploads)] The argument 1 [title] is string in the surface, which PHP would type as string; the PHP constructor types it as mixed.',
            '[Uploads/CreateUpload (POST /uploads)] The body members are [file from file as file, title from title as scalar, tags from tags as list, public from public as scalar (boolean)] in the surface and [file from file as scalar, title from title as file, tags from tags as list, public from public as scalar (boolean)] in PHP.',
        ],
        'a multipart body sent as JSON' => [
            '[Uploads/CreateUpload (POST /uploads)] The surface sends the file [file] and the PHP constructor has no file with a file name.',
            '[Uploads/CreateUpload (POST /uploads)] The argument 0 [file] is file in the surface, which PHP would type as mixed; the PHP constructor types it as string.',
            '[Uploads/CreateUpload (POST /uploads)] The body is multipart in the surface and json in PHP.',
        ],
        'the members that mark a refusal' => [
            '[Things::create (POST /things)] The refusals, by status with the members that mark one, are {"422":["code","detail"]} in the surface and {"422":["code"]} in PHP.',
        ],
        'the status of a refusal' => [
            '[Things::create (POST /things)] The refusals, by status with the members that mark one, are {"422":["code","detail"]} in the surface and {"409":["code","detail"]} in PHP.',
        ],
        'a refusal no longer declared' => [
            '[Things::create (POST /things)] The refusals, by status with the members that mark one, are {"422":["code","detail"]} in the surface and {} in PHP.',
        ],
    ];

    /**
     * The `methods` option gives Go and Rust a method name PHP does not have. The surface carries the name; the
     * comparison is told of the option and does not report it, and reports it when it is not told.
     */
    public function test_a_method_the_host_renames_for_go_and_rust_is_not_a_difference_when_declared(): void
    {
        [$model, $options] = ThingsKit::kit();
        $overrides = ['GET /things/{id}/export' => ['name' => 'exportLink']];
        $surface = SurfaceResolver::resolve($model, $options + ['methods' => $overrides]);
        $php = PhpClientReader::read(M::generate($model, $options));

        $this->assertSame([], SurfaceParity::differences($surface, $php, $overrides));
        $this->assertSame(
            ['[Things::exportLink (GET /things/{id}/export)] The method is named [exportLink] in the surface and [exportUrl] in PHP.'],
            SurfaceParity::differences($surface, $php),
        );
        $this->assertSame(
            ['[Things::exportLink (GET /things/{id}/export)] The methods option names the method [exportUrl] and the surface names it [exportLink].'],
            SurfaceParity::differences($surface, $php, ['GET /things/{id}/export' => ['name' => 'exportUrl']]),
        );
    }

    /**
     * Where the PHP generator stops and the resolver does not. Both run in one build, so the PHP generator's stop is
     * the build's; the resolver does not repeat a check whose subject (a PHP class to hydrate into) it never uses.
     */
    public function test_a_declared_refusal_with_no_php_class_stops_php_and_not_the_surface(): void
    {
        [$model, $options] = ThingsKit::kit();
        unset($options['data']['ThingError']);

        $this->assertSame(['ThingError'], SurfaceResolver::resolve($model, $options)->refusals);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('ThingError');
        M::generate($model, $options);
    }

    /**
     * What an empty list does not say. Each of these changes the PHP client and is not a difference, by decision. Go
     * and Rust have one method where PHP has a raw and a typed one, named as the typed one is, so the raw name beside a
     * typed method is PHP's alone; so is a second name for a typed method. A body taken as one payload argument is
     * PHP's way of passing the same members, and the comparison checks the member each one is read from. The facets of
     * a query family are documentation in PHP, which sends whatever keys the caller gives. A description is not
     * behaviour.
     *
     * @param  Closure(array<string, mixed>, array<string, mixed>): array{0: array<string, mixed>, 1: array<string, mixed>}  $change
     */
    #[DataProvider('notDifferences')]
    public function test_a_change_to_php_that_is_not_a_difference(Closure $change): void
    {
        [$model, $options] = ThingsKit::kit();
        [$changedModel, $changedOptions] = $change($model, $options);
        $before = M::generate($model, $options);
        $after = M::generate($changedModel, $changedOptions);
        $this->assertNotSame($before, $after, 'The case does not change the PHP client.');

        $this->assertSame([], SurfaceParity::differences(SurfaceResolver::resolve($model, $options), PhpClientReader::read($after)));
    }

    /**
     * @return array<string, array{0: Closure}>
     */
    public static function notDifferences(): array
    {
        return [
            'the raw name beside a typed method' => [function (array $model, array $options): array {
                $options['requests']['GET /things']['resource']['raw'] = 'index';

                return [$model, $options];
            }],
            'a body taken as one payload argument' => [function (array $model, array $options): array {
                unset($options['requests']['PUT /things/{id}/note']['resource']['body']);

                return [$model, $options];
            }],
            'a second name for a typed method' => [function (array $model, array $options): array {
                unset($options['requests']['GET /things/{id}']['resource']['typedAliases']);

                return [$model, $options];
            }],
            'a facet of a query family' => [function (array $model, array $options): array {
                $at = ThingsKit::at($model, 'GET /things');
                $model['operations'][$at]['params'][] = ['name' => 'filter[size]', 'type' => ['kind' => 'optional', 'inner' => ['kind' => 'primitive', 'primitive' => 'string']]];
                $model['operations'][$at]['meta']['parameterLocations'][] = ['name' => 'filter[size]', 'in' => 'query'];

                return [$model, $options];
            }],
            'the description of an operation' => [function (array $model, array $options): array {
                $model['operations'][ThingsKit::at($model, 'GET /things')]['doc'] = 'Every thing there is.';

                return [$model, $options];
            }],
        ];
    }
}
