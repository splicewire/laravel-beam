<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot;

use PHPUnit\Framework\TestCase;
use Rushing\Codegen\Model\Primitive;
use Rushing\Codegen\Model\Type;
use Splicewire\Beam\Codegen\Polyglot\Parity\PhpClientReader;
use Splicewire\Beam\Codegen\Polyglot\Parity\SurfaceParity;
use Splicewire\Beam\Codegen\Polyglot\SurfaceResolver;
use Splicewire\Beam\Codegen\Polyglot\UncoveredReason;
use Splicewire\Beam\Codegen\Polyglot\UncoveredShape;
use Splicewire\Beam\Tests\Codegen\Polyglot\PolyglotModel as M;

/**
 * What the resolver decides, one rule to a test, on models small enough to read.
 *
 * {@see SurfaceResolverFixtureTest} pins the totals on the flagship's own model, where a rule that never fires
 * cannot be seen. Each model here makes one rule fire and names what the surface says. Where the PHP generator
 * can write a client for the model, the test also holds the surface to it: the rule is PHP's, read from PHP.
 */
class SurfaceResolverBehaviourTest extends TestCase
{
    private const HASH_A = 'abababababababababababababababababababababababababababababababab';

    private const HASH_C = 'cdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcd';

    public function test_a_record_is_boxed_only_where_a_reference_closes_a_cycle(): void
    {
        [$model, $options] = self::nodes();
        $surface = SurfaceResolver::resolve($model, $options)->toArray();
        $node = self::fields($surface, 'Node');
        $record = fn (string $name): array => ['kind' => 'record', 'name' => $name];

        $this->assertSame(['kind' => 'optional', 'inner' => $record('Node') + ['boxed' => true]], $node['parent'], 'a record that holds itself');
        $this->assertSame(['kind' => 'list', 'inner' => $record('Node')], $node['children'], 'a list is already behind a pointer');
        $this->assertSame(['kind' => 'map', 'inner' => $record('Node')], $node['byKey'], 'and so is a map');
        $this->assertSame($record('Owner'), $node['owner'], 'the way into a cycle is not where it closes');
        $this->assertSame(
            ['kind' => 'optional', 'inner' => $record('Node') + ['boxed' => true]],
            self::fields($surface, 'Owner')['root'],
            'a cycle through a second record, and through an alias, closes on the field that leads back',
        );
    }

    public function test_a_field_is_typed_where_go_and_rust_both_have_the_type_and_is_json_elsewhere(): void
    {
        [$model, $options] = self::nodes();
        $resolved = SurfaceResolver::resolve($model, $options);
        $surface = $resolved->toArray();
        $of = fn (string $kind): array => ['kind' => $kind];

        $this->assertSame([
            'key' => $of('string'),
            'node' => ['kind' => 'optional', 'inner' => ['kind' => 'record', 'name' => 'Node']],
            'loop' => $of('json'),
            'ping' => ['kind' => 'list', 'inner' => $of('json')],
            'colour' => ['kind' => 'enum', 'name' => 'Colour'],
            'level' => ['kind' => 'optional', 'inner' => ['kind' => 'enum', 'name' => 'Level']],
            'ratio' => $of('json'),
            'when' => $of('timestamp'),
            'blob' => $of('bytes'),
            'uuid' => $of('uuid'),
            'any' => $of('json'),
            'weights' => ['kind' => 'map', 'inner' => $of('int')],
            'twice' => ['kind' => 'optional', 'inner' => $of('string')],
            'either' => $of('json'),
            'fixed' => $of('string'),
            'outside' => $of('json'),
        ], self::fields($surface, 'Leaf'));

        $this->assertSame(['Node', 'Owner', 'Leaf'], array_column($surface['types'], 'name'), 'a record no registered operation reaches is not emitted');
        $this->assertSame([
            ['name' => 'Colour', 'source' => 'Colour', 'backing' => 'string', 'cases' => ['red', 'green']],
            ['name' => 'Level', 'source' => 'Level', 'backing' => 'int', 'cases' => [1, 2, 3]],
        ], $surface['enums'], 'an enum neither language can back is JSON where it is used, and is not emitted');
        $this->assertSame(
            ['services' => 1, 'requests' => 2, 'methods' => 2, 'types' => 3, 'enums' => 2, 'refusals' => 0, 'untypedFields' => 6, 'droppedParameters' => 0],
            $resolved->counts(),
            'the six untyped fields are loop, ping, ratio, any, either and outside',
        );
    }

    public function test_query_arguments_are_the_php_constructor_s_with_its_defaults(): void
    {
        [$model, $options] = self::things();
        $list = self::request(SurfaceResolver::resolve($model, $options)->toArray(), 'GET /things');
        $unset = array_column($list['queryArgs'], 'unset', 'name');

        $this->assertSame(['q', 'perPage', 'sortBy', 'page', 'filter'], array_column($list['queryArgs'], 'name'), 'plain parameters in the spec\'s order, then the families');
        $this->assertSame(['q' => 'q', 'perPage' => 'perPage', 'sortBy' => 'sort-by', 'page' => 'page', 'filter' => 'filter'], array_column($list['queryArgs'], 'wire', 'name'));
        $this->assertSame(['q' => 'all', 'perPage' => null, 'sortBy' => null, 'page' => 1, 'filter' => []], $unset, 'what PHP sends for an argument the caller leaves out');
        $this->assertSame([
            'name' => 'filter',
            'wire' => 'filter',
            'type' => ['kind' => 'map', 'inner' => ['kind' => 'string']],
            'required' => false,
            'unset' => [],
            'location' => 'queryFamily',
            'facets' => ['alpha', 'mid', 'zeta'],
            'doc' => 'Keyed by facet: alpha, mid, zeta.',
        ], $list['queryArgs'][4], 'one argument for filter[zeta], filter[alpha] and filter[mid], whatever each facet\'s type');
        $this->assertSame([['wire' => 'per_page', 'reason' => 'nameTaken']], $list['dropped']);
        $this->assertSame([], self::differences($model, $options));
    }

    public function test_a_parameter_php_has_no_argument_for_is_listed_and_never_sent(): void
    {
        $model = M::make()
            ->operation('GET /things', [M::query('perPage'), M::query('per_page'), M::query('fields.name'), M::query('2fa'), M::query('sort-by'), M::query('sortBy')])
            ->toArray();
        $options = ['domains' => ['Things' => ['GET /things']]];
        $resolved = SurfaceResolver::resolve($model, $options);
        $list = self::request($resolved->toArray(), 'GET /things');

        $this->assertSame(['perPage', 'sortBy'], array_column($list['queryArgs'], 'name'));
        $this->assertSame([
            ['wire' => 'per_page', 'reason' => 'nameTaken'],
            ['wire' => 'fields.name', 'reason' => 'notAnIdentifier'],
            ['wire' => '2fa', 'reason' => 'notAnIdentifier'],
            ['wire' => 'sortBy', 'reason' => 'nameTaken'],
        ], $list['dropped']);
        $this->assertSame(4, $resolved->counts()['droppedParameters']);
        $this->assertSame([], self::differences($model, $options));
    }

    public function test_a_body_member_named_as_a_path_argument_is_sent_from_it(): void
    {
        [$model, $options] = self::things();
        $update = self::request(SurfaceResolver::resolve($model, $options)->toArray(), 'POST /things/{id}');

        $this->assertSame(['id'], array_column($update['pathArgs'], 'name'));
        $this->assertSame(['methodField', 'queryField', 'headersField', 'name'], array_column($update['body']['args'], 'name'), 'the body has no argument for id');
        $this->assertSame([
            ['wire' => 'id', 'arg' => 'id', 'echo' => true],
            ['wire' => 'method', 'arg' => 'methodField'],
            ['wire' => 'query', 'arg' => 'queryField'],
            ['wire' => 'headers', 'arg' => 'headersField'],
            ['wire' => 'name', 'arg' => 'name'],
        ], $update['body']['members'], 'and still sends id, from the path argument');
    }

    public function test_a_body_member_named_as_a_property_of_the_php_request_is_renamed_as_php_renames_it(): void
    {
        $reserved = ['config', 'headers', 'query', 'method', 'connector', 'middleware', 'response', 'body'];
        $model = M::make()
            ->operation('POST /things', [M::query('name')], body: array_fill_keys($reserved, M::string()) + ['plain' => M::string()])
            ->operation('POST /uploads', [], body: ['file' => M::string(), 'config' => M::string(), 'headers' => M::listOf(M::string())], meta: ['multipart' => true, 'multipartFile' => 'file'])
            ->toArray();
        $options = [
            'domains' => ['Things' => ['POST /things'], 'Uploads' => ['POST /uploads']],
            'requests' => ['POST /things' => ['resource' => ['raw' => 'createThing', 'parameters' => ['configField' => 'config']]]],
        ];
        $surface = SurfaceResolver::resolve($model, $options)->toArray();
        $create = self::request($surface, 'POST /things');

        $this->assertSame(
            ['config', 'headersField', 'queryField', 'methodField', 'connectorField', 'middlewareField', 'responseField', 'bodyField', 'plain'],
            array_column($create['body']['args'], 'name'),
            'a caller\'s name for one may be given back by resource.parameters: it is a method\'s argument there, not a property',
        );
        $this->assertSame([...$reserved, 'plain'], array_column($create['body']['args'], 'wire'), 'the wire name does not change');
        $this->assertSame(
            ['file', 'configField', 'headersField'],
            array_column(self::request($surface, 'POST /uploads')['body']['args'], 'name'),
            'a multipart part is renamed the same way',
        );
        $this->assertSame([], self::differences($model, $options));
    }

    public function test_a_name_php_keeps_and_its_library_does_not_declare_is_an_argument_like_any_other(): void
    {
        $model = M::make()
            ->operation('GET /things', [M::query('connector'), M::query('middleware'), M::query('body')])
            ->operation('GET /things/{connector}', [M::path('connector')])
            ->operation('DELETE /things/{body}', [M::path('body')])
            ->operation('PUT /things/{connector}', [M::path('connector')], body: ['middleware' => M::string(), 'name' => M::string()])
            ->toArray();
        $options = ['domains' => ['Things' => ['GET /things', 'GET /things/{connector}', 'DELETE /things/{body}', 'PUT /things/{connector}']]];
        $surface = SurfaceResolver::resolve($model, $options)->toArray();

        $this->assertSame(['connector', 'middleware', 'body'], array_column(self::request($surface, 'GET /things')['queryArgs'], 'name'), 'the request has no body, so [body] is no property of it');
        $this->assertSame(['connector'], array_column(self::request($surface, 'GET /things/{connector}')['pathArgs'], 'name'));
        $this->assertSame(['body'], array_column(self::request($surface, 'DELETE /things/{body}')['pathArgs'], 'name'));
        $update = self::request($surface, 'PUT /things/{connector}');
        $this->assertSame(['connector'], array_column($update['pathArgs'], 'name'));
        $this->assertSame(
            ['middlewareField', 'name'],
            array_column($update['body']['args'], 'name'),
            'PHP still renames a body member with one of the eight names',
        );
        $this->assertSame([], self::differences($model, $options), 'and the real PHP generator writes the same requests');
    }

    public function test_a_typed_method_takes_the_name_php_derives_for_it(): void
    {
        [$model, $options] = self::things();
        $surface = SurfaceResolver::resolve($model, $options)->toArray();

        $this->assertSame([
            'Things' => ['list', 'get', 'update', 'deleteThing', 'hashed'],
            'Widgets' => ['get', 'getGadgetTyped', 'otherGadgetTyped'],
        ], self::methodNames($surface), 'the request\'s name less the domain\'s singular, or with Typed where there is nothing to take off');
        $this->assertSame([], self::differences($model, $options));

        $untyped = array_diff_key($options, ['data' => true]);
        $this->assertSame([
            'Things' => ['listThing', 'getThing', 'updateThing', 'deleteThing', 'hashedThing'],
            'Widgets' => ['getWidget', 'getGadget', 'otherGadget'],
        ], self::methodNames(SurfaceResolver::resolve($model, $untyped)->toArray()), 'PHP writes a typed method only for a component the host maps to a class');
        $this->assertSame([], self::differences($model, $untyped));
    }

    public function test_a_component_named_with_a_hash_is_named_without_it_where_that_is_one_type(): void
    {
        [$model, $options] = self::things();
        $types = array_column(SurfaceResolver::resolve($model, $options)->toArray()['types'], 'source', 'name');

        $this->assertSame([
            'Thing' => 'Thing',
            'Widget' => 'Widget__'.self::HASH_A,
            'Gadget_abababab' => 'Gadget__'.self::HASH_A,
            'Gadget_cdcdcdcd' => 'Gadget__'.self::HASH_C,
            'Thing_abababab' => 'Thing__'.self::HASH_A,
        ], $types, 'two components that would share the short name keep eight characters of their hashes');
    }

    public function test_a_method_returns_a_record_where_the_response_is_one_and_the_raw_response_elsewhere(): void
    {
        [$model, $options] = self::returns();
        $surface = SurfaceResolver::resolve($model, $options)->toArray();
        $returns = [];
        foreach ($surface['services'][0]['methods'] as $method) {
            $returns[$method['name']] = $method['returns'];
        }

        $this->assertSame([
            'get' => ['kind' => 'record', 'type' => 'Thing'],
            'colourThing' => ['kind' => 'raw'],
            'allThing' => ['kind' => 'raw'],
            'aliasThing' => ['kind' => 'record', 'type' => 'Thing'],
            'deleteThing' => ['kind' => 'raw'],
        ], $returns, 'an enum, an alias of a list and no response are raw; an alias of a record is the record');
        $this->assertSame([], self::differences($model, $options));
    }

    public function test_every_method_of_an_operation_carries_its_declared_refusals(): void
    {
        [$model, $options] = self::returns();
        $options['requests'] = ['GET /things/{id}' => ['resource' => ['raw' => 'getThing', 'typed' => 'get', 'variants' => [['raw' => 'getFullResponse', 'typed' => 'getFull', 'bind' => ['full' => true]]]]]];
        $surface = SurfaceResolver::resolve($model, $options)->toArray();
        $refusal = [['status' => '404', 'type' => 'ThingError', 'required' => ['code']]];
        $methods = array_column($surface['services'][0]['methods'], null, 'name');

        $this->assertSame($refusal, $methods['get']['refusals']);
        $this->assertSame($refusal, $methods['getFull']['refusals'], 'a variant is the same operation');
        $this->assertSame(['full' => true], (array) $methods['getFull']['binds']);
        $this->assertSame('GET /things/{id}', $methods['getFull']['request']);
        $this->assertSame([], $methods['deleteThing']['refusals']);
        $this->assertSame(['ThingError'], $surface['refusals'], 'the refusal types of the client, each once');
        $this->assertSame([], self::differences($model, $options));
    }

    public function test_the_methods_option_renames_a_method_and_makes_it_raw_and_nothing_else(): void
    {
        [$model, $options] = self::returns();
        $options['methods'] = ['GET /things/{id}' => ['name' => 'fetch', 'returns' => 'raw'], 'DELETE /things/{id}' => ['name' => 'remove']];
        $methods = array_column(SurfaceResolver::resolve($model, $options)->toArray()['services'][0]['methods'], null, 'name');

        $this->assertSame(['fetch', 'colourThing', 'allThing', 'aliasThing', 'remove'], array_keys($methods));
        $this->assertSame(['kind' => 'raw'], $methods['fetch']['returns']);
        $this->assertSame([['status' => '404', 'type' => 'ThingError', 'required' => ['code']]], $methods['fetch']['refusals'], 'a raw method still refuses what the operation declares');
        $this->assertSame([], self::differences($model, $options), 'the comparison is told what the host overrode');

        $unexplained = SurfaceParity::differences(
            SurfaceResolver::resolve($model, $options),
            PhpClientReader::read(M::generate($model, array_diff_key($options, ['methods' => true]))),
        );
        $this->assertNotSame([], $unexplained, 'and names every override it was not told about');
    }

    public function test_a_method_made_raw_reaches_no_type_through_its_response(): void
    {
        [$model, $options] = self::made();
        $names = fn (array $surface): array => [array_column($surface['types'], 'name'), array_column($surface['enums'], 'name'), $surface['refusals']];

        $this->assertSame(
            [['Thing', 'Part', 'ThingError', 'Filter'], ['Colour', 'Mode'], ['ThingError']],
            $names(SurfaceResolver::resolve($model, $options)->toArray()),
            'a method that returns the record reaches it and what its fields name',
        );

        $options['methods'] = ['POST /things/{id}' => ['returns' => 'raw']];
        $surface = SurfaceResolver::resolve($model, $options)->toArray();
        $method = $surface['services'][0]['methods'][0];

        $this->assertSame(['kind' => 'raw'], $method['returns']);
        $this->assertSame(
            [['ThingError', 'Filter'], ['Mode'], ['ThingError']],
            $names($surface),
            'made raw, it reaches the types of its arguments and its refusal, and nothing its response alone names',
        );
        $this->assertSame([['status' => '404', 'type' => 'ThingError', 'required' => ['code']]], $method['refusals']);
        $this->assertSame(
            ['kind' => 'record', 'name' => 'Filter'],
            self::request($surface, 'POST /things/{id}')['body']['args'][0]['type'],
        );
        $this->assertSame([], self::differences($model, $options));
    }

    public function test_a_method_made_raw_keeps_a_response_type_that_something_else_reaches(): void
    {
        [$model, $options] = self::made();
        $options['domains']['Things'][] = 'PUT /things/{id}/swap';
        $options['methods'] = ['POST /things/{id}' => ['returns' => 'raw'], 'PUT /things/{id}/swap' => ['returns' => 'raw']];
        $surface = SurfaceResolver::resolve($model, $options)->toArray();

        $this->assertSame([['kind' => 'raw'], ['kind' => 'raw']], array_column($surface['services'][0]['methods'], 'returns'));
        $this->assertSame(
            ['Thing', 'Part', 'ThingError', 'Filter'],
            array_column($surface['types'], 'name'),
            'the record is an argument of the second operation, which reaches it whatever either returns',
        );
        $this->assertSame(['Colour', 'Mode'], array_column($surface['enums'], 'name'));
        $this->assertSame([], self::differences($model, $options));
    }

    public function test_a_response_go_and_rust_could_not_hold_does_not_stop_a_method_made_raw(): void
    {
        $model = M::make()
            ->record('Stamp', ['created_at' => M::string(), 'createdAt' => M::string()])
            ->operation('GET /stamps/{id}', [M::path('id')], returns: M::ref('Stamp'))
            ->toArray();
        $options = ['domains' => ['Stamps' => ['GET /stamps/{id}']], 'data' => ['Stamp' => 'Acme\\Stamp']];

        try {
            SurfaceResolver::resolve($model, $options);
            $this->fail('A method that returns the record reaches its fields, two of which are one name.');
        } catch (UncoveredShape $refused) {
            $this->assertSame(UncoveredReason::FieldNameTwice, $refused->reason, $refused->getMessage());
        }

        $options['methods'] = ['GET /stamps/{id}' => ['returns' => 'raw']];
        $surface = SurfaceResolver::resolve($model, $options)->toArray();

        $this->assertSame(['kind' => 'raw'], $surface['services'][0]['methods'][0]['returns']);
        $this->assertSame([], $surface['types'], 'no field of the record is read, so none of them collides');
        $this->assertSame([], self::differences($model, $options));
    }

    public function test_a_method_made_raw_must_still_return_something_the_model_has(): void
    {
        $model = M::make()->operation('GET /stamps/{id}', [M::path('id')], returns: M::ref('Missing'))->toArray();
        $options = ['domains' => ['Stamps' => ['GET /stamps/{id}']], 'methods' => ['GET /stamps/{id}' => ['returns' => 'raw']]];

        try {
            SurfaceResolver::resolve($model, $options);
            $this->fail('The response names a component the model does not have.');
        } catch (UncoveredShape $refused) {
            $this->assertSame(UncoveredReason::DanglingReference, $refused->reason, $refused->getMessage());
        }
    }

    public function test_collapse_body_on_an_operation_with_no_body_is_ignored_as_php_ignores_it(): void
    {
        [$model, $options] = self::returns();
        $options['requests'] = ['DELETE /things/{id}' => ['collapseBody' => 'payload']];
        $delete = self::request(SurfaceResolver::resolve($model, $options)->toArray(), 'DELETE /things/{id}');

        $this->assertSame(['kind' => 'none', 'args' => [], 'members' => []], array_intersect_key($delete['body'], ['kind' => 1, 'args' => 1, 'members' => 1]));
        $this->assertSame([], self::differences($model, $options));
    }

    public function test_the_file_of_an_upload_may_be_renamed_and_its_file_name_may_not(): void
    {
        $model = M::make()
            ->operation('POST /uploads', [], body: ['file' => M::string(), 'title' => M::optional(M::string())], meta: ['multipart' => true, 'multipartFile' => 'file'])
            ->toArray();
        $options = [
            'domains' => ['Uploads' => ['POST /uploads']],
            'requests' => ['POST /uploads' => ['resource' => ['raw' => 'upload', 'parameters' => ['fileName' => 'as', 'file' => 'stream']]]],
        ];
        $body = self::request(SurfaceResolver::resolve($model, $options)->toArray(), 'POST /uploads')['body'];

        $this->assertSame('multipart', $body['kind']);
        $this->assertSame(['stream', 'title'], array_column($body['args'], 'name'));
        $this->assertSame(['file', 'title'], array_column($body['args'], 'wire'));
        $this->assertSame(['kind' => 'file'], $body['args'][0]['type']);
        $this->assertSame('stream', $body['fileArg'], 'the file name is no argument of the surface: each runtime takes it with the file');
        $this->assertSame([], self::differences($model, $options));
    }

    /**
     * Two records in a cycle, a record that uses every kind of field, and one nothing reaches.
     *
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private static function nodes(): array
    {
        $model = M::make()
            ->record('Node', ['id' => M::string(), 'parent' => M::optional(M::ref('Node')), 'children' => M::listOf(M::ref('Node')), 'owner' => M::ref('Owner'), 'byKey' => Type::mapOf(M::ref('Node'))])
            ->record('Owner', ['id' => M::string(), 'root' => M::optional(M::ref('NodeRef'))])
            ->record('Unreached', ['id' => M::string()])
            ->alias('NodeId', M::string())
            ->alias('NodeRef', M::ref('Node'))
            ->alias('Loop', M::ref('Loop'))
            ->alias('Ping', M::ref('Pong'))
            ->alias('Pong', M::listOf(M::ref('Ping')))
            ->enum('Colour', ['red', 'green'])
            ->enum('Level', [1, 2, 3], Primitive::Int)
            ->enum('Ratio', [1, 2], Primitive::Float)
            ->record('Leaf', [
                'key' => M::ref('NodeId'),
                'node' => M::optional(M::ref('NodeRef')),
                'loop' => M::ref('Loop'),
                'ping' => M::ref('Ping'),
                'colour' => M::ref('Colour'),
                'level' => M::optional(M::ref('Level')),
                'ratio' => M::ref('Ratio'),
                'when' => Type::primitive(Primitive::Timestamp),
                'blob' => Type::primitive(Primitive::Bytes),
                'uuid' => Type::primitive(Primitive::Uuid),
                'any' => M::json(),
                'weights' => Type::mapOf(M::int()),
                'twice' => M::optional(M::optional(M::string())),
                'either' => Type::union([M::string(), M::int()]),
                'fixed' => Type::literal('leaf'),
                'outside' => Type::external('Carbon\\Carbon'),
            ])
            ->operation('GET /nodes/{id}', [M::path('id')], returns: M::ref('Node'))
            ->operation('GET /leaves/{id}', [M::path('id')], returns: M::ref('Leaf'))
            ->toArray();

        return [$model, ['domains' => ['Nodes' => ['GET /nodes/{id}', 'GET /leaves/{id}']]]];
    }

    /**
     * A list with every kind of query parameter, an update whose body repeats its path argument, and components
     * named with a hash, in two domains.
     *
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private static function things(): array
    {
        $a = self::HASH_A;
        $c = self::HASH_C;
        $model = M::make()
            ->record('Thing', ['id' => M::string()])
            ->record("Widget__{$a}", ['id' => M::string()])
            ->record("Gadget__{$a}", ['id' => M::string()])
            ->record("Gadget__{$c}", ['id' => M::string()])
            ->record("Thing__{$a}", ['id' => M::string()])
            ->operation(
                'GET /things',
                [
                    M::query('q'), M::query('perPage', M::optional(M::int())), M::query('per_page', M::optional(M::int())), M::query('sort-by'),
                    M::query('filter[zeta]'), M::query('filter[alpha]'), M::query('filter[mid]', M::optional(M::int())), M::query('page', M::optional(M::int())),
                ],
                returns: M::ref('Thing'),
                many: true,
                meta: ['parameterDefaults' => ['page' => 1, 'q' => 'all']],
            )
            ->operation('GET /things/{id}', [M::path('id')], returns: M::ref('Thing'))
            ->operation(
                'POST /things/{id}',
                [M::path('id')],
                body: ['id' => M::string(), 'method' => M::string(), 'query' => M::optional(M::string()), 'headers' => M::listOf(M::string()), 'name' => M::optional(M::string())],
                returns: M::ref('Thing'),
            )
            ->operation('GET /widgets/{id}', [M::path('id')], returns: M::ref("Widget__{$a}"))
            ->operation('GET /gadgets/{id}', [M::path('id')], returns: M::ref("Gadget__{$a}"))
            ->operation('GET /gadgets/{id}/other', [M::path('id')], returns: M::ref("Gadget__{$c}"))
            ->operation('GET /things/{id}/hashed', [M::path('id')], returns: M::ref("Thing__{$a}"))
            ->operation('DELETE /things/{id}', [M::path('id')])
            ->toArray();

        return [$model, [
            'domains' => [
                'Things' => ['GET /things', 'GET /things/{id}', 'POST /things/{id}', 'DELETE /things/{id}', 'GET /things/{id}/hashed'],
                'Widgets' => ['GET /widgets/{id}', 'GET /gadgets/{id}', 'GET /gadgets/{id}/other'],
            ],
            'data' => [
                'Thing' => 'Acme\\Thing',
                "Widget__{$a}" => 'Acme\\Widget',
                "Gadget__{$a}" => 'Acme\\GadgetA',
                "Gadget__{$c}" => 'Acme\\GadgetB',
                "Thing__{$a}" => 'Acme\\ThingH',
            ],
        ]];
    }

    /**
     * One operation for each thing a response can be, and a declared refusal.
     *
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private static function returns(): array
    {
        $model = M::make()
            ->record('Thing', ['id' => M::string()])
            ->record('ThingError', ['code' => M::string()])
            ->enum('Colour', ['red'])
            ->alias('Things', M::listOf(M::ref('Thing')))
            ->alias('TheThing', M::ref('Thing'))
            ->operation(
                'GET /things/{id}',
                [M::path('id'), M::query('full', M::optional(M::bool()))],
                returns: M::ref('Thing'),
                meta: ['errors' => ['404' => ['ref' => 'ThingError', 'required' => ['code']]]],
            )
            ->operation('GET /things/{id}/colour', [M::path('id')], returns: M::ref('Colour'))
            ->operation('GET /things/{id}/all', [M::path('id')], returns: M::ref('Things'))
            ->operation('GET /things/{id}/alias', [M::path('id')], returns: M::ref('TheThing'))
            ->operation('DELETE /things/{id}', [M::path('id')])
            ->toArray();

        return [$model, [
            'domains' => ['Things' => ['GET /things/{id}', 'GET /things/{id}/colour', 'GET /things/{id}/all', 'GET /things/{id}/alias', 'DELETE /things/{id}']],
            'data' => ['Thing' => 'Acme\\Thing', 'ThingError' => 'Acme\\ThingError'],
        ]];
    }

    /**
     * One operation whose response, argument and refusal each reach types of their own, and a second (not registered
     * until a test adds it) that takes the first one's response record as an argument.
     *
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private static function made(): array
    {
        $refusal = ['errors' => ['404' => ['ref' => 'ThingError', 'required' => ['code']]]];
        $model = M::make()
            ->record('Thing', ['id' => M::string(), 'colour' => M::ref('Colour'), 'part' => M::ref('Part')])
            ->record('Part', ['id' => M::string()])
            ->record('ThingError', ['code' => M::string()])
            ->record('Filter', ['mode' => M::ref('Mode')])
            ->enum('Colour', ['red'])
            ->enum('Mode', ['all'])
            ->operation('POST /things/{id}', [M::path('id')], body: ['filter' => M::ref('Filter')], returns: M::ref('Thing'), meta: $refusal)
            ->operation('PUT /things/{id}/swap', [M::path('id')], body: ['thing' => M::ref('Thing')], returns: M::ref('Thing'))
            ->toArray();

        return [$model, [
            'domains' => ['Things' => ['POST /things/{id}']],
            'data' => ['Thing' => 'Acme\\Thing', 'ThingError' => 'Acme\\ThingError'],
        ]];
    }

    /**
     * What the comparison with the PHP client says, the client being the real generator's for the same model and
     * options. The `methods` option is not the PHP generator's, so it goes to the comparison and not to PHP.
     *
     * @param  array<string, mixed>  $model
     * @param  array<string, mixed>  $options
     * @return list<string>
     */
    private static function differences(array $model, array $options): array
    {
        return SurfaceParity::differences(
            SurfaceResolver::resolve($model, $options),
            PhpClientReader::read(M::generate($model, array_diff_key($options, ['methods' => true]))),
            $options['methods'] ?? [],
        );
    }

    /**
     * @param  array<string, mixed>  $surface
     * @return array<string, mixed>
     */
    private static function request(array $surface, string $key): array
    {
        foreach ($surface['services'] as $service) {
            foreach ($service['requests'] as $request) {
                if ($request['key'] === $key) {
                    return $request;
                }
            }
        }

        self::fail("The surface has no request [{$key}].");
    }

    /**
     * @param  array<string, mixed>  $surface
     * @return array<string, array<string, mixed>>
     */
    private static function fields(array $surface, string $type): array
    {
        foreach ($surface['types'] as $emitted) {
            if ($emitted['name'] === $type) {
                return array_column($emitted['fields'], 'type', 'name');
            }
        }

        self::fail("The surface has no type [{$type}].");
    }

    /**
     * @param  array<string, mixed>  $surface
     * @return array<string, list<string>>
     */
    private static function methodNames(array $surface): array
    {
        $names = [];
        foreach ($surface['services'] as $service) {
            $names[$service['domain']] = array_column($service['methods'], 'name');
        }

        return $names;
    }
}
