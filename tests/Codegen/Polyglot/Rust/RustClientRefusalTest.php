<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot\Rust;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Splicewire\Beam\Codegen\Polyglot\Rust\RustClientGenerator;
use Splicewire\Beam\Codegen\Polyglot\Rust\Unemittable;
use Splicewire\Beam\Codegen\Polyglot\Rust\UnemittableReason;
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
 * Every reason the Rust emitter stops, on a surface built to have that one thing wrong with it.
 *
 * The surfaces are built by hand: most of these the resolver would have stopped on first, and the emitter still has to
 * stop on its own, because it writes any surface it is given. Each refusal names what was being written, says what is
 * wrong, and ends with its reason, and nothing is returned: there is no client with the shape left out.
 */
final class RustClientRefusalTest extends TestCase
{
    #[DataProvider('cases')]
    public function test_the_emitter_stops(UnemittableReason $reason, Surface $surface, mixed $deny, ?string $where, string $says, mixed $crate = RustClientGenerator::CRATE): void
    {
        try {
            (new RustClientGenerator)->emit($surface, $deny, $crate);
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
        $this->assertCount(19, $reasons, 'the reasons the Rust emitter stops for');
    }

    /**
     * Each case differs from a surface the emitter writes by one thing, so the refusal is that thing's.
     */
    public function test_the_surface_the_cases_start_from_is_written(): void
    {
        $files = (new RustClientGenerator)->emit(self::surface([self::things(
            self::method('list', self::get('ListThing', query: [self::arg('kind', self::enum(), ArgLocation::Query, unset: 'a')])),
            self::method('get', self::get('GetThing', [self::path('id')], route: '/things/{id}'), returns: new Returns(ReturnsKind::Record, 'Thing')),
            self::method('create', self::post('CreateThing', self::json(self::arg('name', self::string(), required: true))), refusals: [new Refusal('422', 'Thing', [])]),
            self::method('upload', self::post('UploadThing', new Body(BodyKind::Multipart, [self::arg('file', SurfaceType::of(TypeKind::File), ArgLocation::Part, true)], [new BodyMember('file', 'file')], 'file'), route: '/uploads')),
        )]), ['src/api/nothing_*.rs']);

        $this->assertSame(['MANIFEST.json', 'src/api/enums.rs', 'src/api/mod.rs', 'src/api/things.rs', 'src/api/types.rs', 'tests/conformance/table.rs'], array_keys($files));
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
        $list = self::method('list', self::get());
        $ghost = new SurfaceType(TypeKind::Record, null, 'Ghost');
        $thing = static fn (RecordField ...$fields): RecordType => new RecordType('Thing', 'ThingData', $fields);
        $one = static fn (Method ...$methods): Surface => self::surface([self::things(...$methods)]);
        $create = static fn (Body $body): Surface => $one(self::method('create', self::post('CreateThing', $body)));
        $query = static fn (Arg $arg): Surface => $one(self::method('list', self::get(query: [$arg])));
        $bound = static fn (array $binds): Surface => $one(self::method('listSome', self::get(query: [
            self::arg('limit', SurfaceType::of(TypeKind::Int), ArgLocation::Query),
            self::arg('kind', self::enum(), ArgLocation::Query),
            self::arg('tags', new SurfaceType(TypeKind::ListOf, self::string()), ArgLocation::Query),
        ]), $binds));

        return [
            'a surface of another contract version' => [UnemittableReason::ContractVersion, new Surface(SurfaceResolver::CONTRACT + 1, [], [], [], []), [], null, 'version ['.(SurfaceResolver::CONTRACT + 1).']'],

            'a domain named for a module the client holds' => [UnemittableReason::ModuleName, self::surface([new Service('Types', [$list])]), [], 'service Types', '[types]'],
            'a domain named for a method of the client' => [UnemittableReason::AccessorName, self::surface([new Service('Builder', [$list])]), [], 'service Builder', '[Client::builder]'],
            'a domain with no method' => [UnemittableReason::EmptyService, self::surface([new Service('Things', [])]), [], 'service Things', 'no method'],

            'two domains with one module' => [UnemittableReason::NameTwice, self::surface([new Service('GuestTokens', [$list]), new Service('guest_tokens', [$list])]), [], 'service guest_tokens', '[guest_tokens]'],
            'two records with one name' => [UnemittableReason::NameTwice, self::surface([self::things($list)], [$thing(), new RecordType('thing', 'Other', [])]), [], 'type thing', '[Thing]'],
            'two enums with one name' => [UnemittableReason::NameTwice, self::surface([self::things($list)], enums: [new EnumType('Kind', 'K', 'string', ['a']), new EnumType('kind', 'K2', 'string', ['a'])]), [], 'enum kind', '[Kind]'],
            'two fields of a record with one name' => [UnemittableReason::NameTwice, self::surface([self::things($list)], [$thing(new RecordField('created_at', $string), new RecordField('createdAt', $string))]), [], 'type Thing.createdAt', '[created_at]'],
            'two cases of an enum with one variant' => [UnemittableReason::NameTwice, self::surface([self::things($list)], enums: [new EnumType('Kind', 'K', 'string', ['a-b', 'a_b'])]), [], 'enum Kind', '[AB]'],
            'two methods of a service with one name' => [UnemittableReason::NameTwice, $one($list, self::method('List', self::get('OtherThing', route: '/other'))), [], 'Things.List', '[list]'],
            'two requests with one builder' => [UnemittableReason::NameTwice, $one($list, self::method('other', self::get('list_thing', route: '/other'))), [], 'GET /other', '[list_thing]'],
            'a request whose input is the service' => [UnemittableReason::NameTwice, self::surface([new Service('ThingInput', [self::method('create', self::post('Thing', self::json(self::arg('name', $string))))])]), [], 'POST /things', '[ThingInput]'],
            'two path arguments with one name' => [UnemittableReason::NameTwice, $one(self::method('get', self::get('GetThing', [self::path('thingId'), self::path('thing_id')], route: '/things/{thingId}/{thing_id}'))), [], 'GET /things/{thingId}/{thing_id}', '[thing_id]'],
            'a path argument named for the builder' => [UnemittableReason::NameTwice, $one(self::method('get', self::get('Thing', [self::path('thing')], route: '/things/{thing}'))), [], 'GET /things/{thing}', '[thing]'],
            'two arguments of an input with one name' => [UnemittableReason::NameTwice, $create(self::json(self::arg('per_page', $int), self::arg('perPage', $int))), [], 'POST /things', '[per_page]'],

            'a record named for a type every file uses' => [UnemittableReason::ReservedName, self::surface([self::things($list)], [new RecordType('Option', 'OptionData', [])]), [], 'type Option', '[Option]'],
            'an enum named for a type every file uses' => [UnemittableReason::ReservedName, self::surface([self::things($list)], enums: [new EnumType('result', 'R', 'string', ['a'])]), [], 'enum result', '[Result]'],
            'a domain named for a type every file uses' => [UnemittableReason::ReservedName, self::surface([new Service('String', [$list])]), [], 'service String', '[String]'],

            'a record with no letter in its name' => [UnemittableReason::EmptyName, self::surface([self::things($list)], [new RecordType('—', 'Dash', [])]), [], 'type —', '[—]'],
            'a field with no letter in its name' => [UnemittableReason::EmptyName, self::surface([self::things($list)], [$thing(new RecordField('***', $string))]), [], 'type Thing.***', '[***]'],
            'an enum case with no letter in it' => [UnemittableReason::EmptyName, self::surface([self::things($list)], enums: [new EnumType('Kind', 'K', 'string', ['%'])]), [], 'enum Kind', '[%]'],

            'a field of a record the surface does not declare' => [UnemittableReason::UnknownType, self::surface([self::things($list)], [$thing(new RecordField('owner', new SurfaceType(TypeKind::Optional, $ghost)))]), [], 'type Thing.owner', 'the record [Ghost]'],
            'an argument of an enum the surface does not declare' => [UnemittableReason::UnknownType, $query(self::arg('kind', new SurfaceType(TypeKind::Enum, null, 'Ghost'), ArgLocation::Query)), [], 'GET /things kind', 'the enum [Ghost]'],
            'a return of a record the surface does not declare' => [UnemittableReason::UnknownType, $one(self::method('list', self::get(), returns: new Returns(ReturnsKind::RecordList, 'Ghost'))), [], 'Things.list', 'the record [Ghost]'],
            'a refusal of a record the surface does not declare' => [UnemittableReason::UnknownType, $one(self::method('list', self::get(), refusals: [new Refusal('422', 'Ghost', [])])), [], 'Things.list', 'the record [Ghost]'],
            'a listed refusal the surface does not declare' => [UnemittableReason::UnknownType, self::surface([self::things($list)], refusals: ['Ghost']), [], 'refusals', 'the record [Ghost]'],

            'bytes in a record' => [UnemittableReason::TypeHasNoRustForm, self::surface([self::things($list)], [$thing(new RecordField('blob', SurfaceType::of(TypeKind::Bytes)))]), [], 'type Thing.blob', '[bytes]'],
            'a list that does not say what it holds' => [UnemittableReason::TypeHasNoRustForm, self::surface([self::things($list)], [$thing(new RecordField('tags', SurfaceType::of(TypeKind::ListOf)))]), [], 'type Thing.tags', 'does not say what it holds'],
            'a file in a JSON body' => [UnemittableReason::TypeHasNoRustForm, $create(self::json(self::arg('file', $file))), [], 'POST /things file', '[file]'],
            'a method that returns a record and names none' => [UnemittableReason::TypeHasNoRustForm, $one(self::method('list', self::get(), returns: new Returns(ReturnsKind::Record))), [], 'Things.list', 'does not name one'],

            'a path argument that is a boolean' => [UnemittableReason::ArgumentHasNoHelper, $one(self::method('get', self::get('GetThing', [self::path('flag', $bool)], route: '/things/{flag}'))), [], 'Things.get', '[flag]'],
            'a query argument that is JSON' => [UnemittableReason::ArgumentHasNoHelper, $query(self::arg('filter', $json, ArgLocation::Query)), [], 'GET /things', '[filter]'],
            'a query family that is not strings by name' => [UnemittableReason::ArgumentHasNoHelper, $query(self::arg('filter', new SurfaceType(TypeKind::MapOf, $int), ArgLocation::QueryFamily)), [], 'GET /things', '[filter]'],
            'a part that is a list of booleans' => [UnemittableReason::ArgumentHasNoHelper, $create(new Body(BodyKind::Multipart, [self::arg('flags', new SurfaceType(TypeKind::ListOf, $bool), ArgLocation::Part)], [new BodyMember('flags', 'flags')])), [], 'POST /things', '[flags]'],
            'a file part that may be left out' => [UnemittableReason::ArgumentHasNoHelper, $create(new Body(BodyKind::Multipart, [self::arg('file', $file, ArgLocation::Part)], [new BodyMember('file', 'file')], 'file')), [], 'POST /things', '[file]'],
            'a collapsed body of two arguments' => [UnemittableReason::ArgumentHasNoHelper, $create(new Body(BodyKind::Collapsed, [self::arg('a', $json, required: true), self::arg('b', $json, required: true)])), [], 'POST /things', 'one argument'],
            'a collapsed body that may be left out with nothing to send' => [UnemittableReason::ArgumentHasNoHelper, $create(new Body(BodyKind::Collapsed, [self::arg('payload', $json)])), [], 'POST /things', '[payload]'],
            'a body argument no member sends' => [UnemittableReason::ArgumentHasNoHelper, $create(new Body(BodyKind::Json, [self::arg('name', $string), self::arg('lost', $string)], [new BodyMember('name', 'name')])), [], 'POST /things', '[lost]'],
            'a member of an argument the body does not have' => [UnemittableReason::ArgumentHasNoHelper, $create(new Body(BodyKind::Json, [self::arg('name', $string)], [new BodyMember('name', 'name'), new BodyMember('other', 'other')])), [], 'POST /things', '[other]'],
            'an echo of something that is not a path argument' => [UnemittableReason::ArgumentHasNoHelper, $create(new Body(BodyKind::Json, [self::arg('name', $string)], [new BodyMember('name', 'name'), new BodyMember('id', 'id', true)])), [], 'POST /things', '[id]'],

            'a bind of no argument' => [UnemittableReason::BindValue, $bound(['page' => 1]), [], 'Things.listSome', '[page]'],
            'a bind of a string to a whole number' => [UnemittableReason::BindValue, $bound(['limit' => 'ten']), [], 'Things.listSome', '[limit]'],
            'a bind of an enum to a value it does not declare' => [UnemittableReason::BindValue, $bound(['kind' => 'z']), [], 'Things.listSome', '[kind]'],
            'a bind of a list' => [UnemittableReason::BindValue, $bound(['tags' => ['a']]), [], 'Things.listSome', '[tags]'],

            'two methods of a request with different refusals' => [UnemittableReason::RefusalsDisagree, $one($list, self::method('listStrict', self::get(), refusals: [new Refusal('422', 'Thing', [])])), [], 'GET /things', '[listStrict]'],
            'a refusal for a status class' => [UnemittableReason::RefusalStatus, $one(self::method('list', self::get(), refusals: [new Refusal('4XX', 'Thing', [])])), [], 'GET /things', '[4XX]'],
            'a refusal for a status past 599' => [UnemittableReason::RefusalStatus, $one(self::method('list', self::get(), refusals: [new Refusal('600', 'Thing', [])])), [], 'GET /things', '[600]'],
            'a refusal for a status with a line after it' => [UnemittableReason::RefusalStatus, $one(self::method('list', self::get(), refusals: [new Refusal("404\n", 'Thing', [])])), [], 'GET /things', '[404'],

            'a verb the runtime does not send' => [UnemittableReason::Verb, $one(self::method('probe', new Request('OPTIONS /things', 'OPTIONS', '/things', 'ProbeThing', [], [], new Body(BodyKind::None)))), [], 'OPTIONS /things', '[OPTIONS]'],
            'a JSON body with no member' => [UnemittableReason::EmptyJsonBody, $create(new Body(BodyKind::Json)), [], 'POST /things', 'no member'],

            'an enum with no case' => [UnemittableReason::EnumCases, self::surface([self::things($list)], enums: [new EnumType('Kind', 'K', 'string', [])]), [], 'enum Kind', 'no case'],
            'an enum backed by neither a string nor a whole number' => [UnemittableReason::EnumCases, self::surface([self::things($list)], enums: [new EnumType('Kind', 'K', 'float', [1.5])]), [], 'enum Kind', '[float]'],
            'a string enum with a number for a case' => [UnemittableReason::EnumCases, self::surface([self::things($list)], enums: [new EnumType('Kind', 'K', 'string', ['a', 5])]), [], 'enum Kind', '[5]'],
            'a whole-number enum with a string for a case' => [UnemittableReason::EnumCases, self::surface([self::things($list)], enums: [new EnumType('Kind', 'K', 'int', [1, '2'])]), [], 'enum Kind', '["2"]'],

            'a deny option that is not a list' => [UnemittableReason::DenyGlob, self::surface([self::things($list)]), 'src/api/things.rs', 'deny', 'a list of globs'],
            'a deny entry that is not a string' => [UnemittableReason::DenyGlob, self::surface([self::things($list)]), [5], 'deny', 'Every entry'],
            'a deny entry that is empty' => [UnemittableReason::DenyGlob, self::surface([self::things($list)]), [''], 'deny', 'Every entry'],
            'a deny glob over the files every module needs' => [UnemittableReason::DenyGlob, self::surface([self::things($list)]), ['src/api/*.rs'], 'deny', '[src/api/enums.rs]'],
            'a deny glob over the manifest' => [UnemittableReason::DenyGlob, self::surface([self::things($list)]), ['*.json'], 'deny', '[MANIFEST.json]'],
            'a deny glob over the replay table' => [UnemittableReason::DenyGlob, self::surface([self::things($list)]), ['tests/*'], 'deny', '[tests/conformance/table.rs]'],

            'a crate option that is not a string' => [UnemittableReason::CrateName, self::surface([self::things($list)]), [], 'crate', 'a package name', ['splicewire-connector']],
            'a crate name with a capital letter' => [UnemittableReason::CrateName, self::surface([self::things($list)]), [], 'crate', 'a package name', 'Splicewire-Connector'],
            'a crate name that begins with a digit' => [UnemittableReason::CrateName, self::surface([self::things($list)]), [], 'crate', 'a package name', '9lives'],
            'a crate name with two separators together' => [UnemittableReason::CrateName, self::surface([self::things($list)]), [], 'crate', 'a package name', 'splicewire--connector'],
            'a crate name that ends in a separator' => [UnemittableReason::CrateName, self::surface([self::things($list)]), [], 'crate', 'a package name', 'splicewire-'],
            'a crate name with a line after it' => [UnemittableReason::CrateName, self::surface([self::things($list)]), [], 'crate', 'a package name', "splicewire\n"],
            'a crate name of 65 characters' => [UnemittableReason::CrateName, self::surface([self::things($list)]), [], 'crate', 'at most 64', str_repeat('a', 65)],
            'a crate whose library is a keyword' => [UnemittableReason::CrateName, self::surface([self::things($list)]), [], 'crate', '[async]', 'async'],
            'a crate whose library is a keyword that is never raw' => [UnemittableReason::CrateName, self::surface([self::things($list)]), [], 'crate', '[self]', 'self'],

            'a path too long for a line' => [UnemittableReason::Layout, $one(self::method('get', self::get('GetThing', route: '/'.str_repeat('things/', 16)))), [], 'GET /'.str_repeat('things/', 16), 'columns'],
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
