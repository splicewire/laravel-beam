<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot\Go;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Splicewire\Beam\Codegen\Polyglot\Go\GoClientGenerator;
use Splicewire\Beam\Codegen\Polyglot\Go\TableWriter;
use Splicewire\Beam\Codegen\Polyglot\Go\Unemittable;
use Splicewire\Beam\Codegen\Polyglot\Go\UnemittableReason;
use Splicewire\Beam\Codegen\Polyglot\Surface\Arg;
use Splicewire\Beam\Codegen\Polyglot\Surface\ArgLocation;
use Splicewire\Beam\Codegen\Polyglot\Surface\Body;
use Splicewire\Beam\Codegen\Polyglot\Surface\BodyKind;
use Splicewire\Beam\Codegen\Polyglot\Surface\BodyMember;
use Splicewire\Beam\Codegen\Polyglot\Surface\EnumType;
use Splicewire\Beam\Codegen\Polyglot\Surface\Method;
use Splicewire\Beam\Codegen\Polyglot\Surface\RecordField;
use Splicewire\Beam\Codegen\Polyglot\Surface\RecordType;
use Splicewire\Beam\Codegen\Polyglot\Surface\Refusal;
use Splicewire\Beam\Codegen\Polyglot\Surface\Request;
use Splicewire\Beam\Codegen\Polyglot\Surface\Returns;
use Splicewire\Beam\Codegen\Polyglot\Surface\ReturnsKind;
use Splicewire\Beam\Codegen\Polyglot\Surface\Service;
use Splicewire\Beam\Codegen\Polyglot\Surface\Surface;
use Splicewire\Beam\Codegen\Polyglot\Surface\SurfaceType;
use Splicewire\Beam\Codegen\Polyglot\Surface\TypeKind;
use Splicewire\Beam\Codegen\Polyglot\SurfaceResolver;

/**
 * Every reason the Go emitter stops, on a surface built to have that one thing wrong with it.
 *
 * The surfaces are built by hand: most of these the resolver would have stopped on first, and the emitter still has to
 * stop on its own, because it writes any surface it is given. Each refusal names what was being written, says what is
 * wrong, and ends with its reason, and nothing is returned: there is no client with the shape left out.
 */
final class GoClientRefusalTest extends TestCase
{
    #[DataProvider('cases')]
    public function test_the_emitter_stops(UnemittableReason $reason, Surface $surface, mixed $deny, ?string $where, string $says, mixed $module = GoClientGenerator::MODULE): void
    {
        try {
            (new GoClientGenerator)->emit($surface, $deny, $module);
        } catch (Unemittable $refused) {
            $this->assertSame($reason, $refused->reason, $refused->getMessage());
            $this->assertSame($where, $refused->where, $refused->getMessage());
            $this->assertStringContainsString($says, $refused->getMessage());
            $this->assertStringEndsWith("({$reason->value})", $refused->getMessage());

            return;
        }

        $this->fail("The emitter wrote a surface it should have refused as {$reason->value}.");
    }

    public function test_every_reason_has_a_constructed_case(): void
    {
        $covered = array_values(array_unique(array_map(static fn (array $case): string => $case[0]->value, self::cases())));
        $reasons = array_map(static fn (UnemittableReason $reason): string => $reason->value, UnemittableReason::cases());
        sort($covered);
        sort($reasons);

        $this->assertSame($reasons, $covered);
        $this->assertCount(17, $reasons, 'the reasons the Go emitter stops for');
    }

    /**
     * Each case differs from a surface the emitter writes by one thing, so the refusal is that thing's.
     */
    public function test_the_surface_the_cases_start_from_is_written(): void
    {
        $files = (new GoClientGenerator)->emit(self::surface([self::things(
            self::method('list', self::get('ListThing', query: [self::arg('kind', self::enum(), ArgLocation::Query, unset: 'a')])),
            self::method('get', self::get('GetThing', [self::path('id')], route: '/things/{id}'), returns: new Returns(ReturnsKind::Record, 'Thing')),
            self::method('create', self::post('CreateThing', self::json(self::arg('name', self::string(), required: true))), refusals: [new Refusal('422', 'Thing', [])]),
            self::method('upload', self::post('UploadThing', new Body(BodyKind::Multipart, [self::arg('file', SurfaceType::of(TypeKind::File), ArgLocation::Part, true)], [new BodyMember('file', 'file')], 'file'), route: '/uploads')),
        )]), ['api/nothing_*_service.go']);

        $this->assertSame(['MANIFEST.json', 'api/client.go', 'api/enums.go', 'api/things_service.go', 'api/types.go', TableWriter::PATH], array_keys($files));
    }

    /**
     * A name Go keeps is a name the emitter marks, so a surface that uses one is written, not refused.
     */
    public function test_a_name_the_emitter_can_mark_is_written(): void
    {
        $files = (new GoClientGenerator)->emit(self::surface(
            [
                new Service('Client', [self::method('error', self::get('GetType', [self::path('type'), self::path('input')], route: '/types/{type}/{input}'))]),
                new Service('2fa', [self::method('do', self::get('ListCode', route: '/codes'))]),
            ],
            [new RecordType('Thing', 'ThingData', [new RecordField('error', self::string()), new RecordField('marshal_json', self::string()), new RecordField('2fa', self::string())])],
        ));

        $this->assertSame(['MANIFEST.json', 'api/2fa_service.go', 'api/client.go', 'api/client_service.go', 'api/enums.go', 'api/types.go', TableWriter::PATH], array_keys($files));
        $this->assertStringContainsString('func (s *ClientService) Error(ctx context.Context, type_ string, input_ string) (*runtime.Response, error) {', $files['api/client_service.go']);
        $this->assertStringContainsString('func (s *N2faService) Do(ctx context.Context) (*runtime.Response, error) {', $files['api/2fa_service.go']);
        $this->assertStringContainsString("\tN2fa *N2faService\n", $files['api/client.go']);

        // The table of the replay names a domain, a method and an argument as the surface does, each as a string.
        $this->assertStringContainsString("\t\"2fa\": func(c *call) {\n\t\tswitch c.method {\n\t\tcase \"do\":\n\t\t\tc.sent(c.client.N2fa.Do(c.ctx))\n", $files[TableWriter::PATH]);
        $this->assertStringContainsString("\t\tcase \"error\":\n\t\t\tc.sent(c.client.Client.Error(c.ctx, positional[string](c, \"type\"), positional[string](c, \"input\")))\n", $files[TableWriter::PATH]);
        $this->assertStringContainsString("\tError_       string `json:\"error\"`\n\tMarshalJSON_ string `json:\"marshal_json\"`\n\tN2fa         string `json:\"2fa\"`\n", $files['api/types.go']);
    }

    /**
     * A Go constant cannot hold negative zero, and JSON text can: a member of a JSON body is sent the text.
     */
    public function test_a_member_unset_at_negative_zero_is_sent_as_its_json(): void
    {
        $float = SurfaceType::of(TypeKind::Float);
        $files = (new GoClientGenerator)->emit(self::surface([self::things(
            self::method('create', self::post('CreateThing', self::json(self::arg('ratio', $float, unset: -0.0), self::arg('scale', $float, unset: 0.5)))),
        )]));

        $this->assertStringContainsString("\trequest.MemberOrJSON(\"ratio\", input.Ratio, \"-0.0\")\n", $files['api/things_service.go']);
        $this->assertStringContainsString("\trequest.MemberOr(\"scale\", input.Scale, 0.5)\n", $files['api/things_service.go']);
    }

    /**
     * @return array<string, array{0: UnemittableReason, 1: Surface, 2: mixed, 3: string|null, 4: string, 5?: mixed}>
     */
    public static function cases(): array
    {
        $string = self::string();
        $int = SurfaceType::of(TypeKind::Int);
        $bool = SurfaceType::of(TypeKind::Bool);
        $json = SurfaceType::of(TypeKind::Json);
        $file = SurfaceType::of(TypeKind::File);
        $strings = new SurfaceType(TypeKind::ListOf, $string);
        $list = self::method('list', self::get());
        $base = self::surface([self::things($list)]);
        $ghost = new SurfaceType(TypeKind::Record, null, 'Ghost');
        $thing = static fn (RecordField ...$fields): RecordType => new RecordType('Thing', 'ThingData', $fields);
        $records = static fn (RecordType ...$types): Surface => self::surface([self::things($list)], array_values($types));
        $enums = static fn (EnumType ...$enums): Surface => self::surface([self::things($list)], enums: array_values($enums));
        $one = static fn (Method ...$methods): Surface => self::surface([self::things(...$methods)]);
        $create = static fn (Body $body): Surface => $one(self::method('create', self::post('CreateThing', $body)));
        $query = static fn (Arg $arg): Surface => $one(self::method('list', self::get(query: [$arg])));
        $part = static fn (Arg $arg, ?string $file = null): Surface => $create(new Body(BodyKind::Multipart, [$arg], [new BodyMember($arg->wire, $arg->name)], $file));
        $refused = static fn (string $status): Surface => $one(self::method('list', self::get(), refusals: [new Refusal($status, 'Thing', [])]));
        $bound = static fn (array $binds): Surface => $one(self::method('listSome', self::get(query: [
            self::arg('name', self::string(), ArgLocation::Query),
            self::arg('limit', SurfaceType::of(TypeKind::Int), ArgLocation::Query),
            self::arg('ratio', SurfaceType::of(TypeKind::Float), ArgLocation::Query),
            self::arg('kind', self::enum(), ArgLocation::Query),
            self::arg('tags', new SurfaceType(TypeKind::ListOf, self::string()), ArgLocation::Query),
        ]), $binds));

        return [
            'a surface of another contract version' => [UnemittableReason::ContractVersion, new Surface(SurfaceResolver::CONTRACT + 1, [], [], [], []), [], null, 'version ['.(SurfaceResolver::CONTRACT + 1).']'],

            'a domain with no method' => [UnemittableReason::EmptyService, self::surface([new Service('Things', [])]), [], 'service Things', 'no method'],

            'two domains with one field on the client' => [UnemittableReason::NameTwice, self::surface([new Service('GuestTokens', [$list]), new Service('guest_tokens', [$list])]), [], 'service guest_tokens', '[Client.GuestTokens], which is the field of the domain [GuestTokens]'],
            'two domains an initialism makes one' => [UnemittableReason::NameTwice, self::surface([new Service('ApiKeys', [$list]), new Service('APIKeys', [$list])]), [], 'service APIKeys', '[Client.APIKeys]'],
            'two records with one name' => [UnemittableReason::NameTwice, $records($thing(), new RecordType('thing', 'Other', [])), [], 'type thing', 'the Go struct [Thing], which the type [Thing] already is'],
            'two enums with one name' => [UnemittableReason::NameTwice, $enums(new EnumType('Kind', 'K', 'string', ['a']), new EnumType('kind', 'K2', 'string', ['b'])), [], 'enum kind', 'the Go type [Kind], which the enum [Kind] already is'],
            'an enum with the name of a record' => [UnemittableReason::NameTwice, $enums(new EnumType('thing', 'T', 'string', ['a'])), [], 'enum thing', 'the Go type [Thing], which the type [Thing] already is'],
            'an enum case with the name of a record' => [UnemittableReason::NameTwice, $records($thing(), new RecordType('KindA', 'KindAData', [])), [], 'enum Kind', 'Its case [a] would be the Go constant [KindA], which the type [KindA] already is'],
            'an enum case with the name of an enum' => [UnemittableReason::NameTwice, $enums(new EnumType('Kind', 'K', 'string', ['a']), new EnumType('KindA', 'K2', 'string', ['b'])), [], 'enum KindA', 'the Go type [KindA], which a constant of the enum [Kind] already is'],
            'two enums with one constant' => [UnemittableReason::NameTwice, $enums(new EnumType('Kind', 'K', 'string', ['a_b']), new EnumType('KindA', 'K2', 'string', ['b'])), [], 'enum KindA', 'Its case [b] would be the Go constant [KindAB], which a constant of the enum [Kind] already is'],
            'two fields of a record with one name' => [UnemittableReason::NameTwice, $records($thing(new RecordField('created_at', $string), new RecordField('createdAt', $string))), [], 'type Thing.createdAt', 'the Go field [CreatedAt], which the field [created_at] already is'],
            'two fields of a record an initialism makes one' => [UnemittableReason::NameTwice, $records($thing(new RecordField('thing_id', $string), new RecordField('thingID', $string))), [], 'type Thing.thingID', '[ThingID]'],
            'two fields of a record a mark makes one' => [UnemittableReason::NameTwice, $records($thing(new RecordField('error', $string), new RecordField('Error_', $string))), [], 'type Thing.Error_', 'the Go field [Error_], which the field [error] already is'],
            'two cases of an enum with one constant' => [UnemittableReason::NameTwice, $enums(new EnumType('Kind', 'K', 'string', ['a-b', 'a_b'])), [], 'enum Kind', 'Its case [a_b] would be the Go constant [KindAB], which another of its cases already is'],
            'two cases of an enum a sign makes one' => [UnemittableReason::NameTwice, $enums(new EnumType('Kind', 'K', 'int', [1, -1])), [], 'enum Kind', 'Its case [-1] would be the Go constant [Kind1]'],
            'two methods of a service with one name' => [UnemittableReason::NameTwice, $one($list, self::method('List', self::get('OtherThing', route: '/other'))), [], 'Things.List', 'the Go method [List], which the method [list] already is'],
            'two requests of a service with one builder' => [UnemittableReason::NameTwice, $one($list, self::method('other', self::get('list_thing', route: '/other'))), [], 'GET /other', '[ThingsListThingRequest], which is the builder of [GET /things]'],
            'two requests of two services with one builder' => [UnemittableReason::NameTwice, self::surface([self::things($list), new Service('ThingsList', [self::method('list', self::get('Thing', route: '/other'))])]), [], 'GET /other', 'Its builder would be the Go function [ThingsListThingRequest], which the builder of [GET /things] already is'],
            'an enum case with the name of a builder' => [UnemittableReason::NameTwice, $enums(new EnumType('Things', 'T', 'string', ['list_thing_request'])), [], 'GET /things', 'Its builder would be the Go function [ThingsListThingRequest], which a constant of the enum [Things] already is'],
            'an enum with the name of an input' => [UnemittableReason::NameTwice, self::surface([self::things(self::method('create', self::post('CreateThing', self::json(self::arg('name', $string)))))], enums: [new EnumType('things_create_thing_input', 'I', 'string', ['a'])]), [], 'POST /things', 'Its input would be the Go struct [ThingsCreateThingInput], which the enum [things_create_thing_input] already is'],
            'a record with the name of a service' => [UnemittableReason::NameTwice, $records($thing(), new RecordType('ThingsService', 'ServiceData', [])), [], 'service Things', 'the Go struct [ThingsService], which the type [ThingsService] already is'],
            'a record with the name of a builder' => [UnemittableReason::NameTwice, $records($thing(), new RecordType('ThingsListThingRequest', 'RequestData', [])), [], 'GET /things', 'Its builder would be the Go function [ThingsListThingRequest], which the type [ThingsListThingRequest] already is'],
            'a record with the name of an input' => [UnemittableReason::NameTwice, self::surface([self::things(self::method('create', self::post('CreateThing', self::json(self::arg('name', $string)))))], [$thing(), new RecordType('ThingsCreateThingInput', 'InputData', [])]), [], 'POST /things', 'Its input would be the Go struct [ThingsCreateThingInput], which the type [ThingsCreateThingInput] already is'],
            'two path arguments with one name' => [UnemittableReason::NameTwice, $one(self::method('get', self::get('GetThing', [self::path('thingId'), self::path('thing_id')], route: '/things/{thingId}/{thing_id}'))), [], 'GET /things/{thingId}/{thing_id}', 'Its path argument [thing_id] would be the Go parameter [thingID]'],
            'two path arguments a mark makes one' => [UnemittableReason::NameTwice, $one(self::method('get', self::get('GetThing', [self::path('type'), self::path('type_')], route: '/things/{type}/{type_}'))), [], 'GET /things/{type}/{type_}', 'the Go parameter [type_]'],
            'two arguments of an input with one name' => [UnemittableReason::NameTwice, $create(self::json(self::arg('per_page', $int), self::arg('perPage', $int))), [], 'POST /things', 'Its argument [perPage] would be the Go field [PerPage]'],
            'a body argument and a query argument with one name' => [UnemittableReason::NameTwice, $one(self::method('create', new Request('POST /things', 'POST', '/things', 'CreateThing', [], [self::arg('dry_run', $bool, ArgLocation::Query)], self::json(self::arg('dryRun', $bool))))), [], 'POST /things', 'Its argument [dry_run] would be the Go field [DryRun]'],

            'a domain named for the method that sends a built request' => [UnemittableReason::ReservedName, self::surface([new Service('do', [$list])]), [], 'service do', '[Client.Do], which the generated client already has'],
            'a record named for the client' => [UnemittableReason::ReservedName, $records(new RecordType('client', 'ClientData', [])), [], 'type client', 'the Go struct [Client], which is the generated client'],
            'an enum named for the constructor of the client' => [UnemittableReason::ReservedName, $enums(new EnumType('new_client', 'N', 'string', ['a'])), [], 'enum new_client', 'the Go type [NewClient], which is the constructor of the generated client'],
            'an enum case named for the constructor of the client' => [UnemittableReason::ReservedName, $enums(new EnumType('New', 'N', 'string', ['client'])), [], 'enum New', 'Its case [client] would be the Go constant [NewClient], which is the constructor of the generated client'],
            'a method `go vet` holds to a standard signature' => [UnemittableReason::ReservedName, $one(self::method('marshalJSON', self::get())), [], 'Things.marshalJSON', 'the Go method [MarshalJSON]'],
            'a method that would read a byte' => [UnemittableReason::ReservedName, $one(self::method('read_byte', self::get())), [], 'Things.read_byte', 'the Go method [ReadByte]'],

            'a domain with no letter in its name' => [UnemittableReason::EmptyName, self::surface([new Service('—', [$list])]), [], 'service —', 'The name [—]'],
            'a record with no letter in its name' => [UnemittableReason::EmptyName, $records(new RecordType('—', 'Dash', [])), [], 'type —', 'The name [—]'],
            'a field with no letter in its name' => [UnemittableReason::EmptyName, $records($thing(new RecordField('***', $string))), [], 'type Thing.***', 'The name [***]'],
            'a field with no name' => [UnemittableReason::EmptyName, $records($thing(new RecordField('', $string))), [], 'type Thing.', 'The name []'],
            'an enum with no letter in its name' => [UnemittableReason::EmptyName, $enums(new EnumType('%', 'P', 'string', ['a'])), [], 'enum %', 'The name [%]'],
            'an enum case with no letter in it' => [UnemittableReason::EmptyName, $enums(new EnumType('Kind', 'K', 'string', ['%'])), [], 'enum Kind', 'The case [%]'],
            'an enum case that is empty' => [UnemittableReason::EmptyName, $enums(new EnumType('Kind', 'K', 'string', ['a', ''])), [], 'enum Kind', 'The case []'],
            'a method with no letter in its name' => [UnemittableReason::EmptyName, $one(self::method('…', self::get())), [], 'Things.…', 'The name […]'],
            'a request with no letter in its name' => [UnemittableReason::EmptyName, $one(self::method('list', self::get('—'))), [], 'GET /things', 'The name [—]'],
            'a path argument with no letter in its name' => [UnemittableReason::EmptyName, $one(self::method('get', self::get('GetThing', [self::path('_')], route: '/things/{_}'))), [], 'GET /things/{_}', 'The name [_]'],
            'an argument with no letter in its name' => [UnemittableReason::EmptyName, $query(self::arg('[]', $string, ArgLocation::Query)), [], 'GET /things', 'The name [[]]'],

            'a field of a record the surface does not declare' => [UnemittableReason::UnknownType, $records($thing(new RecordField('owner', new SurfaceType(TypeKind::Optional, $ghost)))), [], 'type Thing.owner', 'Its type is the record [Ghost]'],
            'an argument of an enum the surface does not declare' => [UnemittableReason::UnknownType, $query(self::arg('kind', new SurfaceType(TypeKind::Enum, null, 'Ghost'), ArgLocation::Query)), [], 'GET /things kind', 'Its type is the enum [Ghost]'],
            'an argument of a list of a record the surface does not declare' => [UnemittableReason::UnknownType, $create(self::json(self::arg('owners', new SurfaceType(TypeKind::ListOf, $ghost)))), [], 'POST /things owners', 'Its type is the record [Ghost]'],
            'a return of a record the surface does not declare' => [UnemittableReason::UnknownType, $one(self::method('list', self::get(), returns: new Returns(ReturnsKind::RecordList, 'Ghost'))), [], 'Things.list', 'Its return is the record [Ghost]'],
            'a refusal of a record the surface does not declare' => [UnemittableReason::UnknownType, $one(self::method('list', self::get(), refusals: [new Refusal('422', 'Ghost', [])])), [], 'Things.list', 'Its refusal for [422] is the record [Ghost]'],
            'a listed refusal the surface does not declare' => [UnemittableReason::UnknownType, self::surface([self::things($list)], refusals: ['Ghost']), [], 'refusals', 'Its entry is the record [Ghost]'],

            'bytes in a record' => [UnemittableReason::TypeHasNoGoForm, $records($thing(new RecordField('blob', SurfaceType::of(TypeKind::Bytes)))), [], 'type Thing.blob', 'The type [bytes]'],
            'a list that does not say what it holds' => [UnemittableReason::TypeHasNoGoForm, $records($thing(new RecordField('tags', SurfaceType::of(TypeKind::ListOf)))), [], 'type Thing.tags', 'The type [list] does not say what it holds'],
            'an optional that does not say what it holds' => [UnemittableReason::TypeHasNoGoForm, $records($thing(new RecordField('note', SurfaceType::of(TypeKind::Optional)))), [], 'type Thing.note', 'The type [optional] does not say what it holds'],
            'a map argument that does not say what it holds' => [UnemittableReason::TypeHasNoGoForm, $create(self::json(self::arg('meta', SurfaceType::of(TypeKind::MapOf)))), [], 'POST /things meta', 'The type [map] does not say what it holds'],
            'a file in a JSON body' => [UnemittableReason::TypeHasNoGoForm, $create(self::json(self::arg('file', $file))), [], 'POST /things file', 'The type [file]'],
            'a file a JSON body names as its upload' => [UnemittableReason::TypeHasNoGoForm, $create(new Body(BodyKind::Json, [self::arg('file', $file, required: true)], [new BodyMember('file', 'file')], 'file')), [], 'POST /things file', 'only as the file of an upload'],
            'a file as a whole body' => [UnemittableReason::TypeHasNoGoForm, $create(new Body(BodyKind::Collapsed, [self::arg('file', $file, required: true)], [], 'file')), [], 'POST /things file', 'only as the file of an upload'],
            'a second file in an upload' => [UnemittableReason::TypeHasNoGoForm, $create(new Body(BodyKind::Multipart, [self::arg('file', $file, ArgLocation::Part, true), self::arg('cover', $file, ArgLocation::Part, true)], [new BodyMember('file', 'file'), new BodyMember('cover', 'cover')], 'file')), [], 'POST /things cover', 'The type [file]'],
            'a file in a query' => [UnemittableReason::TypeHasNoGoForm, $query(self::arg('file', $file, ArgLocation::Query)), [], 'GET /things file', 'The type [file]'],
            'a method that returns a record and names none' => [UnemittableReason::TypeHasNoGoForm, $one(self::method('list', self::get(), returns: new Returns(ReturnsKind::Record))), [], 'Things.list', 'does not name one'],
            'a method that returns a list of records and names none' => [UnemittableReason::TypeHasNoGoForm, $one(self::method('list', self::get(), returns: new Returns(ReturnsKind::RecordList))), [], 'Things.list', 'does not name one'],

            'a field key with a quote' => [UnemittableReason::FieldKey, $records($thing(new RecordField('na"me', $string))), [], 'type Thing.na"me', 'Its wire key [na"me]'],
            'a field key with an apostrophe' => [UnemittableReason::FieldKey, $records($thing(new RecordField("a'b", $string))), [], "type Thing.a'b", "Its wire key [a'b]"],
            'a field key with a comma' => [UnemittableReason::FieldKey, $records($thing(new RecordField('a,b', $string))), [], 'type Thing.a,b', 'Its wire key [a,b]'],
            'a field key with a backtick' => [UnemittableReason::FieldKey, $records($thing(new RecordField('a`b', $string))), [], 'type Thing.a`b', 'Its wire key [a`b]'],
            'a field key with a backslash' => [UnemittableReason::FieldKey, $records($thing(new RecordField('a\\b', $string))), [], 'type Thing.a\\b', 'Its wire key [a\\b]'],
            'a field key with a letter outside ASCII' => [UnemittableReason::FieldKey, $records($thing(new RecordField('café', $string))), [], 'type Thing.café', 'Its wire key [café]'],
            'a field key with a line after it' => [UnemittableReason::FieldKey, $records($thing(new RecordField("id\n", $string))), [], "type Thing.id\n", 'Its wire key [id'],
            'a field key with a tab' => [UnemittableReason::FieldKey, $records($thing(new RecordField("a\tb", $string))), [], "type Thing.a\tb", 'Its wire key [a'],

            'a path argument that is a boolean' => [UnemittableReason::ArgumentHasNoHelper, $one(self::method('get', self::get('GetThing', [self::path('flag', $bool)], route: '/things/{flag}'))), [], 'Things.get', 'the argument [flag] (bool, required) as a path argument'],
            'a path argument that is a number with a fraction' => [UnemittableReason::ArgumentHasNoHelper, $one(self::method('get', self::get('GetThing', [self::path('ratio', SurfaceType::of(TypeKind::Float))], route: '/things/{ratio}'))), [], 'Things.get', 'the argument [ratio] (float, required) as a path argument'],
            'a bound path argument that is a boolean' => [UnemittableReason::ArgumentHasNoHelper, $one(self::method('getOn', self::get('GetThing', [self::path('flag', $bool)], route: '/things/{flag}'), ['flag' => true])), [], 'GET /things/{flag}', 'the argument [flag] (bool, required) as a path argument'],
            'a query argument that is JSON' => [UnemittableReason::ArgumentHasNoHelper, $query(self::arg('filter', $json, ArgLocation::Query)), [], 'GET /things', 'the argument [filter] (json, unset value null) as a query argument'],
            'a query argument that is a timestamp' => [UnemittableReason::ArgumentHasNoHelper, $query(self::arg('since', SurfaceType::of(TypeKind::Timestamp), ArgLocation::Query)), [], 'GET /things', 'the argument [since]'],
            'a query argument whose unset value is not one of its type' => [UnemittableReason::ArgumentHasNoHelper, $query(self::arg('limit', $int, ArgLocation::Query, unset: 'ten')), [], 'GET /things', 'the argument [limit] (int, unset value "ten") as a query argument'],
            'a query argument whose unset value is not a number' => [UnemittableReason::ArgumentHasNoHelper, $query(self::arg('ratio', SurfaceType::of(TypeKind::Float), ArgLocation::Query, unset: NAN)), [], 'GET /things', 'the argument [ratio] (float, unset value NAN) as a query argument'],
            'a query argument whose unset value is negative zero' => [UnemittableReason::ArgumentHasNoHelper, $query(self::arg('ratio', SurfaceType::of(TypeKind::Float), ArgLocation::Query, unset: -0.0)), [], 'GET /things', 'the argument [ratio] (float, unset value -0.0) as a query argument'],
            'a query argument whose unset value is not UTF-8' => [UnemittableReason::ArgumentHasNoHelper, $query(self::arg('name', $string, ArgLocation::Query, unset: "a\xFF")), [], 'GET /things', 'the argument [name]'],
            'a query argument of an enum whose unset value it does not declare' => [UnemittableReason::ArgumentHasNoHelper, $query(self::arg('kind', self::enum(), ArgLocation::Query, unset: 'z')), [], 'GET /things', 'the argument [kind]'],
            'a query list with something to send when it is unset' => [UnemittableReason::ArgumentHasNoHelper, $query(self::arg('tags', $strings, ArgLocation::Query, unset: ['a'])), [], 'GET /things', 'the argument [tags] (list<string>, unset value ["a"]) as a query argument'],
            'a query list of lists' => [UnemittableReason::ArgumentHasNoHelper, $query(self::arg('tags', new SurfaceType(TypeKind::ListOf, $strings), ArgLocation::Query)), [], 'GET /things', 'the argument [tags]'],
            'a query family that is not strings by name' => [UnemittableReason::ArgumentHasNoHelper, $query(self::arg('filter', new SurfaceType(TypeKind::MapOf, $int), ArgLocation::QueryFamily)), [], 'GET /things', 'the argument [filter] (map<int>, unset value null) as a query family'],
            'a query family with something to send when it is unset' => [UnemittableReason::ArgumentHasNoHelper, $query(self::arg('filter', new SurfaceType(TypeKind::MapOf, $string), ArgLocation::QueryFamily, unset: ['kind' => 'a'])), [], 'GET /things', 'as a query family'],
            'a part that is a list of booleans' => [UnemittableReason::ArgumentHasNoHelper, $part(self::arg('flags', new SurfaceType(TypeKind::ListOf, $bool), ArgLocation::Part)), [], 'POST /things', 'the argument [flags] (list<bool>, unset value null) as a part of a multipart body'],
            'a part that is JSON' => [UnemittableReason::ArgumentHasNoHelper, $part(self::arg('meta', $json, ArgLocation::Part)), [], 'POST /things', 'the argument [meta]'],
            'a part whose unset value is not one of its type' => [UnemittableReason::ArgumentHasNoHelper, $part(self::arg('title', $string, ArgLocation::Part, unset: 5)), [], 'POST /things', 'the argument [title] (string, unset value 5) as a part of a multipart body'],
            'a part whose unset value is negative zero' => [UnemittableReason::ArgumentHasNoHelper, $part(self::arg('ratio', SurfaceType::of(TypeKind::Float), ArgLocation::Part, unset: -0.0)), [], 'POST /things', 'the argument [ratio] (float, unset value -0.0) as a part of a multipart body'],
            'a part list with something to send when it is unset' => [UnemittableReason::ArgumentHasNoHelper, $part(self::arg('tags', $strings, ArgLocation::Part, unset: ['a'])), [], 'POST /things', 'the argument [tags]'],
            'a part list of JSON with something to send when it is unset' => [UnemittableReason::ArgumentHasNoHelper, $part(self::arg('rows', new SurfaceType(TypeKind::ListOf, $json), ArgLocation::Part, unset: [1])), [], 'POST /things', 'the argument [rows]'],
            'a file part that may be left out' => [UnemittableReason::ArgumentHasNoHelper, $part(self::arg('file', $file, ArgLocation::Part), 'file'), [], 'POST /things', 'the argument [file] (file, unset value null) as a file of a multipart body'],
            'a file part that is not a file' => [UnemittableReason::ArgumentHasNoHelper, $part(self::arg('file', $string, ArgLocation::Part, true), 'file'), [], 'POST /things', 'the argument [file] (string, required) as a file of a multipart body'],
            'a collapsed body of two arguments' => [UnemittableReason::ArgumentHasNoHelper, $create(new Body(BodyKind::Collapsed, [self::arg('a', $json, required: true), self::arg('b', $json, required: true)])), [], 'POST /things', 'one argument'],
            'a collapsed body of no argument' => [UnemittableReason::ArgumentHasNoHelper, $create(new Body(BodyKind::Collapsed)), [], 'POST /things', 'one argument'],
            'a collapsed body with a member' => [UnemittableReason::ArgumentHasNoHelper, $create(new Body(BodyKind::Collapsed, [self::arg('payload', $json, required: true)], [new BodyMember('payload', 'payload')])), [], 'POST /things', 'no member'],
            'a collapsed body whose unset value JSON has no form for' => [UnemittableReason::ArgumentHasNoHelper, $create(new Body(BodyKind::Collapsed, [self::arg('payload', $json, unset: INF)])), [], 'POST /things', 'the argument [payload] (json, unset value INF) as a whole body'],
            'a member whose unset value JSON has no form for' => [UnemittableReason::ArgumentHasNoHelper, $create(self::json(self::arg('ratios', new SurfaceType(TypeKind::ListOf, SurfaceType::of(TypeKind::Float)), unset: [NAN]))), [], 'POST /things', 'the argument [ratios] (list<float>, unset value [0]) as a member of a JSON body'],
            'a member whose unset value is not UTF-8' => [UnemittableReason::ArgumentHasNoHelper, $create(self::json(self::arg('name', $string, unset: "a\xFF"))), [], 'POST /things', 'as a member of a JSON body'],
            'a collapsed body that may be left out with nothing to send' => [UnemittableReason::ArgumentHasNoHelper, $create(new Body(BodyKind::Collapsed, [self::arg('payload', $json)])), [], 'POST /things', 'the argument [payload] (json, unset value null) as a whole body'],
            'a body argument no member sends' => [UnemittableReason::ArgumentHasNoHelper, $create(new Body(BodyKind::Json, [self::arg('name', $string), self::arg('lost', $string)], [new BodyMember('name', 'name')])), [], 'POST /things', 'Nothing in its body sends the argument [lost]'],
            'an argument of a request with no body' => [UnemittableReason::ArgumentHasNoHelper, $create(new Body(BodyKind::None, [self::arg('lost', $string)])), [], 'POST /things', 'Nothing in its body sends the argument [lost]'],
            'a member of an argument the body does not have' => [UnemittableReason::ArgumentHasNoHelper, $create(new Body(BodyKind::Json, [self::arg('name', $string)], [new BodyMember('name', 'name'), new BodyMember('other', 'other')])), [], 'POST /things', 'Its body member [other] is supplied by [other]'],
            'an echo of something that is not a path argument' => [UnemittableReason::ArgumentHasNoHelper, $create(new Body(BodyKind::Json, [self::arg('name', $string)], [new BodyMember('name', 'name'), new BodyMember('id', 'id', true)])), [], 'POST /things', 'Its body member [id] sends the path argument [id] again'],

            'a bind of no argument' => [UnemittableReason::BindValue, $bound(['page' => 1]), [], 'Things.listSome', 'It binds [page], which is not an argument of its request'],
            'a bind of a string to a whole number' => [UnemittableReason::BindValue, $bound(['limit' => 'ten']), [], 'Things.listSome', 'It binds [limit] to ["ten"], which is not a constant of the type [int]'],
            'a bind of a number with a fraction to a whole number' => [UnemittableReason::BindValue, $bound(['limit' => 1.5]), [], 'Things.listSome', 'It binds [limit] to [1.5]'],
            'a bind of a number that is not finite' => [UnemittableReason::BindValue, $bound(['ratio' => INF]), [], 'Things.listSome', 'It binds [ratio] to [INF], which is not a constant of the type [float]'],
            'a bind of negative zero' => [UnemittableReason::BindValue, $bound(['ratio' => -0.0]), [], 'Things.listSome', 'It binds [ratio] to [-0.0], which is not a constant of the type [float]'],
            'a bind of a string that is not UTF-8' => [UnemittableReason::BindValue, $bound(['name' => "a\xFF"]), [], 'Things.listSome', 'It binds [name] to ["a'],
            'a bind of an enum to a value it does not declare' => [UnemittableReason::BindValue, $bound(['kind' => 'z']), [], 'Things.listSome', 'It binds [kind] to ["z"], which is not a constant of the type [enum Kind]'],
            'a bind of a list' => [UnemittableReason::BindValue, $bound(['tags' => ['a']]), [], 'Things.listSome', 'It binds [tags] to [["a"]]'],
            'a bind of nothing' => [UnemittableReason::BindValue, $bound(['limit' => null]), [], 'Things.listSome', 'It binds [limit] to [null]'],

            'two methods of a request with different refusals' => [UnemittableReason::RefusalsDisagree, $one($list, self::method('listStrict', self::get(), refusals: [new Refusal('422', 'Thing', [])])), [], 'GET /things', 'Its methods [list] and [listStrict] declare different refusals'],
            'two methods of a request whose refusals require different members' => [UnemittableReason::RefusalsDisagree, $one(self::method('list', self::get(), refusals: [new Refusal('422', 'Thing', [])]), self::method('listStrict', self::get(), refusals: [new Refusal('422', 'Thing', ['id'])])), [], 'GET /things', '[listStrict]'],

            'a refusal for a status class' => [UnemittableReason::RefusalStatus, $refused('4XX'), [], 'GET /things', 'the refusal [Thing] for [4XX]'],
            'a refusal for a status past 599' => [UnemittableReason::RefusalStatus, $refused('600'), [], 'GET /things', '[600]'],
            'a refusal for a status before 100' => [UnemittableReason::RefusalStatus, $refused('099'), [], 'GET /things', '[099]'],
            'a refusal for a status with a line after it' => [UnemittableReason::RefusalStatus, $refused("404\n"), [], 'GET /things', '[404'],
            'a refusal for no status' => [UnemittableReason::RefusalStatus, $refused(''), [], 'GET /things', '[]'],

            'a verb the runtime does not send' => [UnemittableReason::Verb, $one(self::method('probe', new Request('OPTIONS /things', 'OPTIONS', '/things', 'ProbeThing', [], [], new Body(BodyKind::None)))), [], 'OPTIONS /things', 'the HTTP method [OPTIONS]'],
            'a JSON body with no member' => [UnemittableReason::EmptyJsonBody, $create(new Body(BodyKind::Json)), [], 'POST /things', 'no member'],

            'an enum with no case' => [UnemittableReason::EnumCases, $enums(new EnumType('Kind', 'K', 'string', [])), [], 'enum Kind', 'no case'],
            'an enum backed by neither a string nor a whole number' => [UnemittableReason::EnumCases, $enums(new EnumType('Kind', 'K', 'float', [1.5])), [], 'enum Kind', 'Its backing type [float]'],
            'a string enum with a number for a case' => [UnemittableReason::EnumCases, $enums(new EnumType('Kind', 'K', 'string', ['a', 5])), [], 'enum Kind', 'Its case [5] is not a value of its backing type [string]'],
            'a string enum with a case that is not UTF-8' => [UnemittableReason::EnumCases, $enums(new EnumType('Kind', 'K', 'string', ['a', "b\xFF"])), [], 'enum Kind', 'is not UTF-8'],
            'a whole-number enum with a string for a case' => [UnemittableReason::EnumCases, $enums(new EnumType('Kind', 'K', 'int', [1, '2'])), [], 'enum Kind', 'Its case ["2"] is not a value of its backing type [int]'],

            'a deny option that is not a list' => [UnemittableReason::DenyGlob, $base, 'api/things_service.go', 'deny', 'a list of globs'],
            'a deny entry that is not a string' => [UnemittableReason::DenyGlob, $base, [5], 'deny', 'Every entry'],
            'a deny entry that is empty' => [UnemittableReason::DenyGlob, $base, [''], 'deny', 'Every entry'],
            'a deny glob over every Go file' => [UnemittableReason::DenyGlob, $base, ['api/*.go'], 'deny', 'The glob [api/*.go] matches [api/client.go]'],
            'a deny glob over the records' => [UnemittableReason::DenyGlob, $base, ['api/things_service.go', 'api/types.go'], 'deny', '[api/types.go]'],
            'a deny glob over the enums' => [UnemittableReason::DenyGlob, $base, ['*/enums.*'], 'deny', '[api/enums.go]'],
            'a deny glob over the manifest' => [UnemittableReason::DenyGlob, $base, ['*.json'], 'deny', '[MANIFEST.json]'],
            'a deny glob over the table of the replay' => [UnemittableReason::DenyGlob, $base, ['conformance/*'], 'deny', 'The glob [conformance/*] matches [conformance/table_test.go]'],
            'a deny glob over every test file' => [UnemittableReason::DenyGlob, $base, ['api/things_service.go', '*_test.go'], 'deny', '[conformance/table_test.go]'],

            'a module option that is not a string' => [UnemittableReason::ModulePath, $base, [], 'module', 'a module path', ['github.com/splicewire/go-connector']],
            'a module path that is empty' => [UnemittableReason::ModulePath, $base, [], 'module', 'a module path', ''],
            'a module path with a capital in its host' => [UnemittableReason::ModulePath, $base, [], 'module', 'a module path', 'GitHub.com/splicewire/go-connector'],
            'a module path whose first element is not a host' => [UnemittableReason::ModulePath, $base, [], 'module', 'a module path', 'splicewire/go-connector'],
            'a module path with an element that begins with a dot' => [UnemittableReason::ModulePath, $base, [], 'module', 'a module path', 'example.com/.connector'],
            'a module path with an element that ends in a dot' => [UnemittableReason::ModulePath, $base, [], 'module', 'a module path', 'example.com/connector.'],
            'a module path with an empty element' => [UnemittableReason::ModulePath, $base, [], 'module', 'a module path', 'example.com//connector'],
            'a module path that ends in a slash' => [UnemittableReason::ModulePath, $base, [], 'module', 'a module path', 'example.com/connector/'],
            'a module path with a character an import does not hold' => [UnemittableReason::ModulePath, $base, [], 'module', 'a module path', 'example.com/go"connector'],
            'a module path with a line after it' => [UnemittableReason::ModulePath, $base, [], 'module', 'a module path', "github.com/splicewire/go-connector\n"],
            'a module path of 256 characters' => [UnemittableReason::ModulePath, $base, [], 'module', 'at most 255', 'example.com/'.str_repeat('a', 244)],
            'a module path that ends in the first major version' => [UnemittableReason::ModulePath, $base, [], 'module', 'ends in a major version', 'github.com/splicewire/go-connector/v1'],
            'a module path that ends in no major version' => [UnemittableReason::ModulePath, $base, [], 'module', '[example.com/connector/v0]', 'example.com/connector/v0'],
            'a module path that ends in a major version with a zero in front' => [UnemittableReason::ModulePath, $base, [], 'module', 'ends in a major version', 'example.com/connector/v02'],
        ];
    }

    private static function string(): SurfaceType
    {
        return SurfaceType::of(TypeKind::String);
    }

    private static function enum(): SurfaceType
    {
        return new SurfaceType(TypeKind::Enum, null, 'Kind');
    }

    /**
     * A surface with the record `Thing` and the enum `Kind` unless it is given others.
     *
     * @param  list<Service>  $services
     * @param  list<RecordType>|null  $types
     * @param  list<EnumType>|null  $enums
     * @param  list<string>  $refusals
     */
    private static function surface(array $services, ?array $types = null, ?array $enums = null, array $refusals = []): Surface
    {
        return new Surface(
            SurfaceResolver::CONTRACT,
            $services,
            $types ?? [new RecordType('Thing', 'ThingData', [new RecordField('id', self::string())])],
            $enums ?? [new EnumType('Kind', 'KindEnum', 'string', ['a', 'b'])],
            $refusals,
        );
    }

    private static function things(Method ...$methods): Service
    {
        return new Service('Things', array_values($methods));
    }

    /**
     * @param  array<string, mixed>  $binds
     * @param  list<Refusal>  $refusals
     */
    private static function method(string $name, Request $request, array $binds = [], ?Returns $returns = null, array $refusals = []): Method
    {
        return new Method($name, $request, $binds, $returns ?? new Returns(ReturnsKind::Raw), $refusals, '');
    }

    /**
     * @param  list<Arg>  $path
     * @param  list<Arg>  $query
     */
    private static function get(string $name = 'ListThing', array $path = [], array $query = [], string $route = '/things'): Request
    {
        return new Request('GET '.$route, 'GET', $route, $name, $path, $query, new Body(BodyKind::None));
    }

    private static function post(string $name, Body $body, string $route = '/things'): Request
    {
        return new Request('POST '.$route, 'POST', $route, $name, [], [], $body);
    }

    private static function path(string $name, ?SurfaceType $type = null): Arg
    {
        return new Arg($name, $name, $type ?? self::string(), true, null, ArgLocation::Path);
    }

    private static function arg(string $name, SurfaceType $type, ArgLocation $location = ArgLocation::Body, bool $required = false, mixed $unset = null): Arg
    {
        return new Arg($name, $name, $type, $required, $unset, $location);
    }

    /** A JSON body with a member for each argument. */
    private static function json(Arg ...$args): Body
    {
        return new Body(BodyKind::Json, array_values($args), array_map(static fn (Arg $arg): BodyMember => new BodyMember($arg->wire, $arg->name), array_values($args)));
    }
}
