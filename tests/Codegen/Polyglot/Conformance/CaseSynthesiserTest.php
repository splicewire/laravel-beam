<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot\Conformance;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Splicewire\Beam\Codegen\Polyglot\Conformance\CaseKind;
use Splicewire\Beam\Codegen\Polyglot\Conformance\CaseSet;
use Splicewire\Beam\Codegen\Polyglot\Conformance\CaseSynthesiser;
use Splicewire\Beam\Codegen\Polyglot\Conformance\UncasedReason;
use Splicewire\Beam\Codegen\Polyglot\Conformance\WireCase;
use Splicewire\Beam\Codegen\Polyglot\Surface\Arg;
use Splicewire\Beam\Codegen\Polyglot\Surface\ArgLocation;
use Splicewire\Beam\Codegen\Polyglot\Surface\Body;
use Splicewire\Beam\Codegen\Polyglot\Surface\BodyKind;
use Splicewire\Beam\Codegen\Polyglot\Surface\BodyMember;
use Splicewire\Beam\Codegen\Polyglot\Surface\EnumType;
use Splicewire\Beam\Codegen\Polyglot\Surface\Method;
use Splicewire\Beam\Codegen\Polyglot\Surface\RecordField;
use Splicewire\Beam\Codegen\Polyglot\Surface\RecordType;
use Splicewire\Beam\Codegen\Polyglot\Surface\Request;
use Splicewire\Beam\Codegen\Polyglot\Surface\Returns;
use Splicewire\Beam\Codegen\Polyglot\Surface\ReturnsKind;
use Splicewire\Beam\Codegen\Polyglot\Surface\Service;
use Splicewire\Beam\Codegen\Polyglot\Surface\Surface;
use Splicewire\Beam\Codegen\Polyglot\Surface\SurfaceType;
use Splicewire\Beam\Codegen\Polyglot\Surface\TypeKind;
use Splicewire\Beam\Codegen\Polyglot\SurfaceResolver;

/**
 * The cases the synthesiser writes: which a method has, what each argument holds, and every reason a method has
 * none. The models' own cases are pinned byte for byte by {@see WireCorpusTest}; here each rule has a surface built
 * to show it.
 */
final class CaseSynthesiserTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function models(): array
    {
        return array_combine(WireCorpusModels::NAMES, array_map(static fn (string $model): array => [$model], WireCorpusModels::NAMES));
    }

    #[DataProvider('models')]
    public function test_two_runs_write_the_same_cases(string $model): void
    {
        $this->assertSame(self::text(WireCorpusModels::sets($model)), self::text(WireCorpusModels::sets($model)));
    }

    #[DataProvider('models')]
    public function test_every_method_has_a_minimal_case_or_a_reason_it_has_none(string $model): void
    {
        $surface = WireCorpusModels::surface($model);

        foreach ((new CaseSynthesiser($surface))->sets() as $at => $set) {
            $service = $surface->services[$at];
            $minimal = array_values(array_filter($set->cases, static fn (WireCase $case): bool => $case->kind === CaseKind::Minimal));
            $named = [
                ...array_map(static fn (WireCase $case): string => $case->method, $minimal),
                ...array_map(static fn ($uncased): string => $uncased->method, $set->uncased),
            ];
            $methods = array_map(static fn (Method $method): string => $method->name, $service->methods);
            sort($named);
            sort($methods);

            $this->assertSame($service->domain, $set->domain);
            $this->assertSame($methods, $named, $set->domain);
        }
    }

    #[DataProvider('models')]
    public function test_a_path_argument_holds_unreserved_characters_only(string $model): void
    {
        $surface = WireCorpusModels::surface($model);
        $checked = 0;

        foreach ((new CaseSynthesiser($surface))->sets() as $at => $set) {
            $methods = array_column(array_map(static fn (Method $method): array => [$method->name, $method], $surface->services[$at]->methods), 1, 0);

            foreach ($set->cases as $case) {
                foreach ($methods[$case->method]->request->pathArgs as $arg) {
                    if (array_key_exists($arg->name, $case->arguments)) {
                        $this->assertMatchesRegularExpression('/^[A-Za-z0-9._~-]+$/', (string) $case->arguments[$arg->name], "{$case->id()} {$arg->name}");
                        $checked++;
                    }
                }
            }
        }

        $this->assertGreaterThan(0, $checked);
    }

    /**
     * PHP holds a record, a map and an untyped object as an array and sends an empty one as `[]`, where Go and Rust
     * send `{}`. The corpus stays off that difference rather than recording it in every case.
     */
    #[DataProvider('models')]
    public function test_no_argument_holds_an_empty_list_map_or_record(string $model): void
    {
        $empty = [];

        $walk = function (mixed $value, string $at) use (&$walk, &$empty): void {
            if (! is_array($value)) {
                return;
            }

            if ($value === []) {
                $empty[] = $at;
            }

            foreach ($value as $key => $inner) {
                $walk($inner, "{$at}.{$key}");
            }
        };

        foreach (WireCorpusModels::sets($model) as $set) {
            foreach ($set->cases as $case) {
                foreach ($case->arguments as $name => $value) {
                    $walk($value, "{$case->id()} {$name}");
                }
            }
        }

        $this->assertSame([], $empty);
    }

    public function test_the_things_kit_s_cases(): void
    {
        $cases = [];

        foreach (WireCorpusModels::sets('things') as $set) {
            foreach ($set->cases as $case) {
                $cases[$case->id()] = json_encode((object) $case->arguments, JSON_THROW_ON_ERROR);
            }
        }

        $this->assertCount(24, $cases, 'the cases of the things kit');

        $file = '{"filename":"file-1.txt","content":"file-1-contents"}';

        foreach ([
            // No argument is required, so the minimal case is empty and the full one differs.
            'Things.list.minimal' => '{}',
            'Things.list.full' => '{"q":"q-1","page":14,"perPage":71,"archived":true,"filter":{"kind":"kind-1","name":"name-1"}}',
            // The first method of a domain is sent twice more.
            'Things.list.guest' => '{}',
            'Things.list.anonymous' => '{}',
            'Things.get.minimal' => '{"thingId":"thing-id-1"}',
            'Things.create.minimal' => '{"name":"name-1","tags":["tags-1","tags-2"]}',
            'Things.create.full' => '{"name":"name-1","note":"note-1","tags":["tags-1","tags-2"],"weight":57}',
            // The members of a payload are arguments like any other.
            'Things.replace.full' => '{"id":"id-1","name":"name-1","note":"note-1"}',
            // `async` is fixed by the method, so no case names it.
            'Things.publish.full' => '{"thing":"thing-1","mode":"mode-1"}',
            'Things.publishNow.full' => '{"thing":"thing-1","mode":"mode-1"}',
            // An untyped object is never empty.
            'Things.import.full' => '{"id":"id-1","payload":{"payload":"payload-1"}}',
            'Uploads.createUpload.minimal' => '{"file":'.$file.',"tags":["tags-1","tags-2"],"public":false}',
            'Uploads.createUpload.full' => '{"file":'.$file.',"title":"title-1","tags":["tags-1","tags-2"],"public":false}',
            'Uploads.createUpload.guest' => '{"file":'.$file.',"tags":["tags-1","tags-2"],"public":false}',
        ] as $id => $arguments) {
            $this->assertSame($arguments, $cases[$id] ?? null, $id);
        }

        // Nothing but the required argument: the full case would be the minimal one again, so there is none.
        $this->assertArrayNotHasKey('Things.get.full', $cases);
        $this->assertArrayNotHasKey('Things.deleteThing.full', $cases);
        // Only the first method of a domain is sent as a guest and with no token.
        $this->assertArrayNotHasKey('Things.get.guest', $cases);
    }

    public function test_a_case_names_its_request_its_auth_and_the_file_argument(): void
    {
        $upload = WireCorpusModels::sets('things')[1]->cases[2];

        $this->assertSame('Uploads.createUpload.guest', $upload->id());
        $this->assertSame(['id', 'request', 'method', 'auth', 'arguments'], array_keys($upload->toArray()));
        $this->assertSame('POST /uploads', $upload->toArray()['request']);
        $this->assertSame('guest', $upload->toArray()['auth']);
        $this->assertSame('file', $upload->job()['file']);
        $this->assertSame('Uploads', $upload->job()['domain']);
        $this->assertSame(['bearer', 'bearer', 'guest', 'none'], array_map(static fn (CaseKind $kind): string => $kind->auth()->value, CaseKind::cases()));
    }

    public function test_each_type_has_one_value_made_from_the_argument_s_name(): void
    {
        $set = self::set([
            self::method('create', self::post(
                self::arg('displayName', TypeKind::String),
                self::arg('owner_id', TypeKind::Uuid),
                self::arg('count', TypeKind::Int),
                self::arg('ratio', TypeKind::Float),
                self::arg('archived', TypeKind::Bool),
                self::arg('dueAt', TypeKind::Timestamp),
                self::arg('meta', TypeKind::Json),
                self::arg('kind', self::type(TypeKind::Enum, name: 'Kind')),
                self::arg('names', self::type(TypeKind::ListOf, self::type(TypeKind::String))),
                self::arg('rows', self::type(TypeKind::ListOf, self::type(TypeKind::Json))),
                self::arg('labels', self::type(TypeKind::MapOf, self::type(TypeKind::Int))),
                self::arg('thing', self::type(TypeKind::Record, name: 'Thing')),
                self::arg('note', self::type(TypeKind::Optional, self::type(TypeKind::String)), required: false),
            )),
        ]);

        $arguments = $set->cases[0]->arguments;

        $this->assertSame('display-name-1', $arguments['displayName']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-8[0-9a-f]{3}-[0-9a-f]{12}$/', $arguments['owner_id']);
        $this->assertSame(10 + crc32('count') % 90, $arguments['count']);
        $this->assertSame(10 + crc32('ratio') % 90 + 0.5, $arguments['ratio']);
        $this->assertSame(crc32('archived') % 2 === 0, $arguments['archived']);
        $this->assertSame('2026-01-02T03:04:05Z', $arguments['dueAt']);
        $this->assertSame(['meta' => 'meta-1'], $arguments['meta']);
        $this->assertSame(['a', 'b'][crc32('kind') % 2], $arguments['kind']);
        $this->assertSame(['names-1', 'names-2'], $arguments['names']);
        $this->assertSame(['rows-1', 2], $arguments['rows']);
        $this->assertSame(['labels-key-1', 'labels-key-2'], array_keys($arguments['labels']));
        $this->assertSame(['id' => 'id-1'], $arguments['thing']);
        $this->assertArrayNotHasKey('note', $arguments);

        $this->assertSame('note-1', $set->cases[1]->arguments['note']);
        $this->assertSame(CaseKind::Full, $set->cases[1]->kind);
    }

    public function test_a_family_of_query_keys_is_a_map_of_its_first_two_keys(): void
    {
        $filter = new Arg('filter', 'filter', self::type(TypeKind::MapOf, self::type(TypeKind::String)), true, null, ArgLocation::QueryFamily, null, ['kind', 'name', 'owner']);
        $set = self::set([self::method('list', new Request('GET /things', 'GET', '/things', 'ListThing', [], [$filter], new Body(BodyKind::None)))]);

        $this->assertSame(['filter' => ['kind' => 'kind-1', 'name' => 'name-1']], $set->cases[0]->arguments);
    }

    public function test_a_record_with_no_required_field_has_its_first_field_set(): void
    {
        $set = self::set(
            [self::method('create', self::post(self::arg('options', self::type(TypeKind::Record, name: 'Options'))))],
            types: [new RecordType('Options', 'OptionsData', [
                new RecordField('depth', self::type(TypeKind::Optional, self::type(TypeKind::String)), null),
                new RecordField('width', self::type(TypeKind::Optional, self::type(TypeKind::String)), null),
            ], null)],
        );

        $this->assertSame(['options' => ['depth' => 'depth-1']], $set->cases[0]->arguments);
        $this->assertSame(['options' => ['depth' => 'depth-1', 'width' => 'width-1']], $set->cases[1]->arguments);
    }

    public function test_an_optional_field_that_would_hold_its_own_record_is_left_out(): void
    {
        $set = self::set(
            [self::method('create', self::post(self::arg('node', self::type(TypeKind::Record, name: 'Node'))))],
            types: [new RecordType('Node', 'NodeData', [
                new RecordField('name', self::type(TypeKind::String), null),
                new RecordField('parent', self::type(TypeKind::Optional, self::type(TypeKind::Record, name: 'Node')), null),
            ], null)],
        );

        $this->assertSame([], $set->uncased);
        $this->assertSame(['node' => ['name' => 'name-1']], $set->cases[0]->arguments);
        $this->assertSame(['Things.create.minimal', 'Things.create.guest', 'Things.create.anonymous'], array_map(static fn (WireCase $case): string => $case->id(), $set->cases));
    }

    /**
     * @return array<string, array{UncasedReason, Method, list<RecordType>, list<EnumType>, string}>
     */
    public static function uncased(): array
    {
        $path = static fn (SurfaceType $type): Method => self::method('get', new Request(
            'GET /things/{thing}',
            'GET',
            '/things/{thing}',
            'GetThing',
            [new Arg('thing', 'thing', $type, true, null, ArgLocation::Path)],
            [],
            new Body(BodyKind::None),
        ));

        $upload = new Body(
            BodyKind::Multipart,
            [self::arg('file', TypeKind::File, ArgLocation::Part), self::arg('thumbnail', TypeKind::File, ArgLocation::Part)],
            [new BodyMember('file', 'file'), new BodyMember('thumbnail', 'thumbnail')],
            'file',
        );

        return [
            'a path argument that is neither a string, an integer nor an enum' => [
                UncasedReason::PathArgumentType, $path(self::type(TypeKind::Bool)), [], [], 'the path argument thing is bool',
            ],
            'a path enum whose every case holds a reserved character' => [
                UncasedReason::PathValueReserved, $path(self::type(TypeKind::Enum, name: 'Scope')), [], [new EnumType('Scope', 'ScopeEnum', 'string', ['a/b', 'c d', '..', "e\n"])], 'every case of Scope, the path argument thing, holds a reserved character',
            ],
            'an argument that holds bytes' => [
                UncasedReason::TypeHasNoValue, self::method('create', self::post(self::arg('blob', TypeKind::Bytes))), [], [], 'blob holds bytes',
            ],
            'a second file argument' => [
                UncasedReason::TypeHasNoValue, self::method('upload', new Request('POST /uploads', 'POST', '/uploads', 'CreateUpload', [], [], $upload)), [], [], "the argument thumbnail is a file and is not the request's file part",
            ],
            'a record that holds itself through required fields' => [
                UncasedReason::RequiredCycle,
                self::method('create', self::post(self::arg('node', self::type(TypeKind::Record, name: 'Node')))),
                [new RecordType('Node', 'NodeData', [new RecordField('next', self::type(TypeKind::Record, name: 'Node'), null)], null)],
                [],
                'the record Node holds itself through required fields',
            ],
            'a record with no field' => [
                UncasedReason::EmptyRecord,
                self::method('create', self::post(self::arg('options', self::type(TypeKind::Record, name: 'Options')))),
                [new RecordType('Options', 'OptionsData', [], null)],
                [],
                'the record Options has no field that can be set',
            ],
        ];
    }

    /**
     * @param  list<RecordType>  $types
     * @param  list<EnumType>  $enums
     */
    #[DataProvider('uncased')]
    public function test_a_method_no_value_can_be_made_up_for_has_no_case_and_a_reason(UncasedReason $reason, Method $method, array $types, array $enums, string $says): void
    {
        $delete = self::method('delete', new Request('DELETE /things', 'DELETE', '/things', 'DeleteThing', [], [], new Body(BodyKind::None)));
        $set = self::set([$method, $delete], $types, $enums);

        $this->assertCount(1, $set->uncased);
        $this->assertSame(['method' => $method->name, 'reason' => $reason->value, 'detail' => $says], $set->uncased[0]->toArray());

        // The method beside it is still cased, and takes the guest and anonymous cases the uncased one could not.
        $this->assertSame(
            ['Things.delete.minimal', 'Things.delete.guest', 'Things.delete.anonymous'],
            array_map(static fn (WireCase $case): string => $case->id(), $set->cases),
        );
    }

    public function test_every_reason_has_a_constructed_case(): void
    {
        $covered = array_values(array_unique(array_map(static fn (array $case): string => $case[0]->value, self::uncased())));
        $reasons = array_map(static fn (UncasedReason $reason): string => $reason->value, UncasedReason::cases());
        sort($covered);
        sort($reasons);

        $this->assertSame($reasons, $covered);
        $this->assertCount(5, $reasons, 'the reasons a method has no case');
    }

    public function test_a_surface_that_names_a_record_it_does_not_hold_is_an_error_not_a_reason(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The surface names the record [Missing] and does not hold it.');

        self::set([self::method('create', self::post(self::arg('thing', self::type(TypeKind::Record, name: 'Missing'))))]);
    }

    public function test_a_surface_that_names_an_enum_it_does_not_hold_is_an_error_not_a_reason(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The surface names the enum [Missing] and does not hold it.');

        self::set([self::method('create', self::post(self::arg('kind', self::type(TypeKind::Enum, name: 'Missing'))))]);
    }

    /**
     * @param  list<CaseSet>  $sets
     */
    private static function text(array $sets): string
    {
        return json_encode(array_map(static fn (CaseSet $set): array => [
            $set->domain,
            array_map(static fn (WireCase $case): array => $case->toArray(), $set->cases),
            array_map(static fn ($uncased): array => $uncased->toArray(), $set->uncased),
        ], $sets), JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    /**
     * The cases of a `Things` service holding these methods. Without types the surface holds a `Thing` record, and
     * without enums a `Kind`.
     *
     * @param  list<Method>  $methods
     * @param  list<RecordType>  $types
     * @param  list<EnumType>  $enums
     */
    private static function set(array $methods, array $types = [], array $enums = []): CaseSet
    {
        return (new CaseSynthesiser(new Surface(
            SurfaceResolver::CONTRACT,
            [new Service('Things', $methods)],
            $types ?: [new RecordType('Thing', 'ThingData', [new RecordField('id', self::type(TypeKind::String), null)], null)],
            $enums ?: [new EnumType('Kind', 'KindEnum', 'string', ['a', 'b'])],
            [],
        )))->sets()[0];
    }

    private static function type(TypeKind $kind, ?SurfaceType $inner = null, ?string $name = null): SurfaceType
    {
        return new SurfaceType($kind, $inner, $name);
    }

    private static function method(string $name, Request $request): Method
    {
        return new Method($name, $request, [], new Returns(ReturnsKind::Raw), [], '');
    }

    /** A request with a JSON body holding a member for each argument. */
    private static function post(Arg ...$args): Request
    {
        $args = array_values($args);

        return new Request('POST /things', 'POST', '/things', 'CreateThing', [], [], new Body(
            BodyKind::Json,
            $args,
            array_map(static fn (Arg $arg): BodyMember => new BodyMember($arg->wire, $arg->name), $args),
        ));
    }

    private static function arg(string $name, TypeKind|SurfaceType $type, ArgLocation $location = ArgLocation::Body, bool $required = true): Arg
    {
        return new Arg($name, $name, $type instanceof SurfaceType ? $type : self::type($type), $required, null, $location);
    }
}
