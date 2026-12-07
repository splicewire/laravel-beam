<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rushing\Codegen\Model\Type;
use Splicewire\Beam\Codegen\Polyglot\SurfaceResolver;
use Splicewire\Beam\Codegen\Polyglot\UncoveredReason;
use Splicewire\Beam\Codegen\Polyglot\UncoveredShape;
use Splicewire\Beam\Tests\Codegen\Polyglot\PolyglotModel as M;

/**
 * Every reason the resolver stops, each on a model built to have that one defect. The flagship fixture has none of
 * them (it resolves), so nothing but these cases shows that a refusal is reachable and says what it should.
 *
 * {@see test_every_reason_has_a_constructed_case} keeps the list closed from this side: a case added to
 * {@see UncoveredReason} without a model here fails.
 */
class SurfaceResolverRefusalTest extends TestCase
{
    private const LIST = 'GET /things';

    private const ITEM = 'GET /things/{id}';

    private const CREATE = 'POST /things';

    private const PART = 'GET /things/{thing}/parts/{part}';

    /**
     * @param  array<string, mixed>  $model
     * @param  array<string, mixed>  $options
     */
    #[DataProvider('cases')]
    public function test_the_resolver_stops(UncoveredReason $reason, array $model, array $options, ?string $operation, string $says): void
    {
        try {
            SurfaceResolver::resolve($model, $options);
        } catch (UncoveredShape $refused) {
            $this->assertSame($reason, $refused->reason, $refused->getMessage());
            $this->assertSame($operation, $refused->operation, $refused->getMessage());
            $this->assertStringContainsString($says, $refused->getMessage());
            $this->assertStringEndsWith("({$reason->value})", $refused->getMessage());

            return;
        }

        $this->fail("The resolver described a model it should have refused as {$reason->value}.");
    }

    public function test_every_reason_has_a_constructed_case(): void
    {
        $covered = array_values(array_unique(array_map(fn (array $case): string => $case[0]->value, self::cases())));
        $reasons = array_map(fn (UncoveredReason $reason): string => $reason->value, UncoveredReason::cases());
        sort($covered);
        sort($reasons);

        $this->assertSame($reasons, $covered);
        $this->assertCount(35, $reasons, 'the refusal reasons of contract version 1');
    }

    /**
     * Each case differs from a model the resolver describes by one thing, so the refusal is that thing's.
     */
    public function test_the_models_the_cases_start_from_are_described(): void
    {
        $surface = SurfaceResolver::resolve(
            self::things()
                ->operation(self::LIST, [M::query('q')], returns: M::ref('Thing'), many: true)
                ->operation(self::ITEM, [M::path('id')], returns: M::ref('Thing'))
                ->operation(self::CREATE, body: ['name' => M::string()])
                ->operation(self::PART, [M::path('thing'), M::path('part')])
                ->operation('POST /things/{id}', [M::path('id')], ['name' => M::string()])
                ->operation('POST /uploads', body: ['file' => M::string(), 'title' => M::string()], meta: ['multipart' => true, 'multipartFile' => 'file'])
                ->toArray(),
            ['domains' => ['Things' => [self::LIST, self::ITEM, self::CREATE, self::PART, 'POST /things/{id}', 'POST /uploads']]],
        );

        $this->assertSame(
            ['ListThing', 'GetThing', 'CreateThing', 'GetPart', 'UpdateThing', 'CreateUpload'],
            array_map(fn ($request): string => $request->name, $surface->requests()),
        );
    }

    /**
     * @return array<string, array{0: UncoveredReason, 1: array<string, mixed>, 2: array<string, mixed>, 3: ?string, 4: string}>
     */
    public static function cases(): array
    {
        $list = self::things()->operation(self::LIST)->toArray();
        $item = self::things()->operation(self::ITEM, [M::path('id')])->toArray();
        $part = self::things()->operation(self::PART, [M::path('thing'), M::path('part')])->toArray();
        $upload = self::things()->operation(self::CREATE, body: ['file' => M::string(), 'title' => M::string()], meta: ['multipart' => true, 'multipartFile' => 'file'])->toArray();
        $error = ['422' => ['ref' => 'ErrorData', 'required' => ['message', 'errors']]];

        return [
            // Inputs the resolver cannot read.
            'includeOption' => [
                UncoveredReason::IncludeOption, $list, ['include' => [self::LIST]] + self::in(self::LIST), null, 'The options carry include',
            ],
            'domainsNotRegistry: no domains' => [
                UncoveredReason::DomainsNotRegistry, $list, [], null, 'missing or is not a map',
            ],
            'domainsNotRegistry: a key where a list belongs' => [
                UncoveredReason::DomainsNotRegistry, $list, ['domains' => ['Things' => self::LIST]], null, 'a domain name with a list',
            ],
            'domainsNotRegistry: a list entry that is not a key' => [
                UncoveredReason::DomainsNotRegistry, $list, ['domains' => ['Things' => [['GET', '/things']]]], null, 'lists something that is not',
            ],
            'registeredTwice: in two domains' => [
                UncoveredReason::RegisteredTwice, $list, ['domains' => ['Things' => [self::LIST], 'Others' => [self::LIST]]], self::LIST, 'registered in [Things] and again in [Others]',
            ],
            'registeredTwice: in one domain' => [
                UncoveredReason::RegisteredTwice, $list, self::in(self::LIST, self::LIST), self::LIST, 'registered in [Things] and again in [Things]',
            ],
            'registeredOperationMissing: every one is named' => [
                UncoveredReason::RegisteredOperationMissing, $list, self::in(self::LIST, 'GET /nowhere', 'DELETE /nothing'), null, 'GET /nowhere, DELETE /nothing.',
            ],
            'modelNotPolyglot: a meta key the model source writes is missing' => [
                UncoveredReason::ModelNotPolyglot, self::withoutMeta($list, 'streamEvents'), self::in(self::LIST), self::LIST, 'Its meta has no streamEvents',
            ],
            'modelNotPolyglot: fewer locations than parameters' => [
                UncoveredReason::ModelNotPolyglot,
                self::things()->operation(self::LIST, [M::query('q')], meta: ['parameterLocations' => []])->toArray(),
                self::in(self::LIST), self::LIST, 'does not have one entry for each parameter',
            ],
            'modelNotPolyglot: a location for another parameter' => [
                UncoveredReason::ModelNotPolyglot,
                self::things()->operation(self::LIST, [M::query('q')], meta: ['parameterLocations' => [['name' => 'other', 'in' => 'query']]])->toArray(),
                self::in(self::LIST), self::LIST, 'does not name the parameter [q] at its position',
            ],
            'modelNotPolyglot: a location the spec does not have' => [
                UncoveredReason::ModelNotPolyglot,
                self::things()->operation(self::LIST, [M::param('q', 'body')])->toArray(),
                self::in(self::LIST), self::LIST, 'places the parameter [q] nowhere the spec allows',
            ],
            'modelNotPolyglot: media types that are not a list' => [
                UncoveredReason::ModelNotPolyglot,
                self::things()->operation(self::LIST, meta: ['requestContent' => M::JSON])->toArray(),
                self::in(self::LIST), self::LIST, 'meta.requestContent is not a list',
            ],
            'methodsOverride: not a map' => [
                UncoveredReason::MethodsOverride, $list, self::in(self::LIST) + ['methods' => 'listAll'], null, 'is not a map',
            ],
            'methodsOverride: an operation the registry does not list' => [
                UncoveredReason::MethodsOverride, $list, self::in(self::LIST) + ['methods' => ['GET /other' => ['name' => 'other']]], 'GET /other', 'the registry does not list it',
            ],
            'methodsOverride: nothing to change' => [
                UncoveredReason::MethodsOverride, $list, self::in(self::LIST) + ['methods' => [self::LIST => []]], self::LIST, 'holds name, returns, or both',
            ],
            'methodsOverride: a key it does not have' => [
                UncoveredReason::MethodsOverride, $list, self::in(self::LIST) + ['methods' => [self::LIST => ['typed' => 'all']]], self::LIST, 'holds name, returns, or both',
            ],
            'methodsOverride: a name that is not an identifier' => [
                UncoveredReason::MethodsOverride, $list, self::in(self::LIST) + ['methods' => [self::LIST => ['name' => 'list-things']]], self::LIST, 'is an identifier',
            ],
            'methodsOverride: a name with a line after it' => [
                UncoveredReason::MethodsOverride, $list, self::in(self::LIST) + ['methods' => [self::LIST => ['name' => "listThings\n"]]], self::LIST, 'is an identifier',
            ],
            'methodsOverride: returns something other than raw' => [
                UncoveredReason::MethodsOverride, $list, self::in(self::LIST) + ['methods' => [self::LIST => ['returns' => 'typed']]], self::LIST, 'can only be raw',
            ],
            'methodsOverride: raw where no method returns a component' => [
                UncoveredReason::MethodsOverride, $list, self::in(self::LIST) + ['methods' => [self::LIST => ['returns' => 'raw']]], self::LIST, 'no method of it returns a component',
            ],
            'danglingReference: an argument' => [
                UncoveredReason::DanglingReference,
                self::things()->operation(self::CREATE, body: ['owner' => M::ref('Missing')])->toArray(),
                self::in(self::CREATE), self::CREATE, 'references [Missing]',
            ],
            'danglingReference: what it returns' => [
                UncoveredReason::DanglingReference,
                self::things()->operation(self::LIST, returns: M::ref('Missing'))->toArray(),
                self::in(self::LIST), self::LIST, 'It returns [Missing]',
            ],
            'danglingReference: a field of a record it reaches' => [
                UncoveredReason::DanglingReference,
                M::make()->record('Thing', ['owner' => M::ref('Missing')])->operation(self::LIST, returns: M::ref('Thing'))->toArray(),
                self::in(self::LIST), self::LIST, 'references [Missing]',
            ],
            'danglingReference: a refusal that is not a record' => [
                UncoveredReason::DanglingReference,
                self::things()->enum('ErrorCode', ['full'])->operation(self::CREATE, meta: ['errors' => ['422' => ['ref' => 'ErrorCode', 'required' => ['code']]]])->toArray(),
                self::in(self::CREATE), self::CREATE, 'which is not a record of the model',
            ],

            // Shapes contract version 1 leaves out.
            'headerOrCookieParameter: a header' => [
                UncoveredReason::HeaderOrCookieParameter,
                self::things()->operation(self::LIST, [M::param('X-Trace', 'header')])->toArray(),
                self::in(self::LIST), self::LIST, 'The parameter [X-Trace] is sent in a header',
            ],
            'headerOrCookieParameter: a cookie' => [
                UncoveredReason::HeaderOrCookieParameter,
                self::things()->operation(self::LIST, [M::param('session', 'cookie')])->toArray(),
                self::in(self::LIST), self::LIST, 'The parameter [session] is sent in a cookie',
            ],
            'unnamedParameter: the spec declares more than the model carries' => [
                UncoveredReason::UnnamedParameter,
                self::things()->operation(self::LIST, meta: ['unnamedParameters' => 2])->toArray(),
                self::in(self::LIST), self::LIST, 'declares 2 parameter(s) the model does not carry',
            ],
            'unnamedParameter: a parameter without a name' => [
                UncoveredReason::UnnamedParameter,
                self::things()->operation(self::LIST, [M::query('')])->toArray(),
                self::in(self::LIST), self::LIST, 'One of its parameters has no name',
            ],
            'requestMediaType: a media type the contract does not cover' => [
                UncoveredReason::RequestMediaType,
                self::things()->operation(self::CREATE, body: ['name' => M::string()], meta: ['requestContent' => ['application/xml']])->toArray(),
                self::in(self::CREATE), self::CREATE, 'It accepts a ["application/xml"] body',
            ],
            'requestMediaType: a body the model does not have' => [
                UncoveredReason::RequestMediaType,
                self::things()->operation(self::CREATE, meta: ['requestContent' => [M::JSON]])->toArray(),
                self::in(self::CREATE), self::CREATE, 'the model has none for it, so PHP sends none',
            ],
            'requestMediaType: PHP sends multipart and the spec lists JSON' => [
                UncoveredReason::RequestMediaType,
                self::things()->operation(self::CREATE, body: ['file' => M::string()], meta: ['multipart' => true, 'multipartFile' => 'file', 'requestContent' => [M::JSON]])->toArray(),
                self::in(self::CREATE), self::CREATE, 'PHP sends its body as multipart/form-data',
            ],
            'requestMediaType: PHP sends JSON and the spec lists multipart' => [
                UncoveredReason::RequestMediaType,
                self::things()->operation(self::CREATE, body: ['name' => M::string()], meta: ['requestContent' => [M::MULTIPART]])->toArray(),
                self::in(self::CREATE), self::CREATE, 'PHP sends its body as application/json',
            ],
            'stream: the route declares events' => [
                UncoveredReason::Stream,
                self::things()->operation(self::LIST, meta: ['streamEvents' => ['delta', 'done']])->toArray(),
                self::in(self::LIST), self::LIST, 'Its route declares a stream',
            ],
            'stream: the host had no route to read' => [
                UncoveredReason::Stream,
                self::things()->operation(self::LIST, meta: ['streamEvents' => null])->toArray(),
                self::in(self::LIST), self::LIST, 'had no route to read for it',
            ],
            'stream: an event-stream response' => [
                UncoveredReason::Stream,
                self::things()->operation(self::LIST, meta: ['responseContent' => ['200' => ['text/event-stream']]])->toArray(),
                self::in(self::LIST), self::LIST, 'Its 200 response is text/event-stream',
            ],
            'argumentType: a boolean in the path' => [
                UncoveredReason::ArgumentType,
                self::things()->operation(self::ITEM, [M::path('id', M::bool())])->toArray(),
                self::in(self::ITEM), self::ITEM, 'The path argument [id] is bool',
            ],
            'argumentType: a record in the query' => [
                UncoveredReason::ArgumentType,
                self::things()->operation(self::LIST, [M::query('like', M::optional(M::ref('Thing')))])->toArray(),
                self::in(self::LIST), self::LIST, 'The query argument [like] is record Thing',
            ],
            'argumentType: a list of booleans as a multipart part' => [
                UncoveredReason::ArgumentType,
                self::things()->operation(self::CREATE, body: ['file' => M::string(), 'flags' => M::listOf(M::bool())], meta: ['multipart' => true, 'multipartFile' => 'file'])->toArray(),
                self::in(self::CREATE), self::CREATE, 'The multipart part [flags] is list<bool>',
            ],
            'argumentType: an optional boolean as a multipart part' => [
                UncoveredReason::ArgumentType,
                self::things()->operation(self::CREATE, body: ['file' => M::string(), 'public' => M::optional(M::bool())], meta: ['multipart' => true, 'multipartFile' => 'file'])->toArray(),
                self::in(self::CREATE), self::CREATE, 'The multipart part [public] is a boolean that may be left out',
            ],
            'argumentType: a boolean multipart part whose declared default is null' => [
                UncoveredReason::ArgumentType,
                self::things()->operation(self::CREATE, body: ['file' => M::string(), 'public' => M::bool()], meta: ['multipart' => true, 'multipartFile' => 'file', 'parameterDefaults' => ['public' => null]])->toArray(),
                self::in(self::CREATE), self::CREATE, 'The multipart part [public] is a boolean that may be left out',
            ],
            'argumentType: a scalar the PHP client types as an array' => [
                UncoveredReason::ArgumentType,
                self::things()->operation(self::LIST, [M::query('mode', Type::literal('fast'))])->toArray(),
                self::in(self::LIST), self::LIST, 'through a literal or an alias',
            ],
            'collapsedMultipart' => [
                UncoveredReason::CollapsedMultipart, $upload, self::in(self::CREATE) + self::hint(self::CREATE, ['collapseBody' => 'payload']), self::CREATE, 'collapseBody is set and its body is multipart',
            ],

            // Shapes for which the PHP generator has no defined answer.
            'placeholderWithoutParameter: no parameter of that name' => [
                UncoveredReason::PlaceholderWithoutParameter,
                self::things()->operation(self::ITEM)->toArray(),
                self::in(self::ITEM), self::ITEM, 'Its path interpolates [id] and no parameter has that name',
            ],
            'placeholderWithoutParameter: a brace PHP does not read' => [
                UncoveredReason::PlaceholderWithoutParameter,
                self::things()->operation('GET /things/{thing-id}')->toArray(),
                self::in('GET /things/{thing-id}'), 'GET /things/{thing-id}', 'holds a brace the PHP generator does not read',
            ],
            'pathOrder' => [
                UncoveredReason::PathOrder,
                self::things()->operation(self::PART, [M::path('part'), M::path('thing')])->toArray(),
                self::in(self::PART), self::PART, 'as [part, thing] and the path has them as [thing, part]',
            ],
            'parameterNameTwice' => [
                UncoveredReason::ParameterNameTwice,
                self::things()->operation(self::LIST, [M::query('q'), M::query('q')])->toArray(),
                self::in(self::LIST), self::LIST, 'Two of its parameters are named [q]',
            ],
            'locationDisagrees: the path interpolates a query parameter' => [
                UncoveredReason::LocationDisagrees,
                self::things()->operation(self::ITEM, [M::param('id', 'query')])->toArray(),
                self::in(self::ITEM), self::ITEM, 'The path interpolates [id] and the spec sends it in the query',
            ],
            'locationDisagrees: a path parameter the path does not have' => [
                UncoveredReason::LocationDisagrees,
                self::things()->operation(self::LIST, [M::path('id')])->toArray(),
                self::in(self::LIST), self::LIST, 'The spec sends [id] in the path, which does not interpolate it',
            ],
            'argumentNameTwice: two path arguments renamed alike' => [
                UncoveredReason::ArgumentNameTwice, $part, self::in(self::PART) + self::hint(self::PART, ['pathParams' => ['thing' => 'id', 'part' => 'id']]), self::PART, 'Two path arguments are named [id]',
            ],
            'argumentNameTwice: two body members that are one argument' => [
                UncoveredReason::ArgumentNameTwice,
                self::things()->operation(self::CREATE, body: ['display_name' => M::string(), 'displayName' => M::string()])->toArray(),
                self::in(self::CREATE), self::CREATE, 'Two body members are the argument [displayName]',
            ],
            'argumentNameTwice: fileName beside a file' => [
                UncoveredReason::ArgumentNameTwice,
                self::things()->operation(self::CREATE, body: ['file' => M::string(), 'file_name' => M::string()], meta: ['multipart' => true, 'multipartFile' => 'file'])->toArray(),
                self::in(self::CREATE), self::CREATE, 'An argument is named [fileName]',
            ],
            'argumentNameTwice: one name once cased' => [
                UncoveredReason::ArgumentNameTwice,
                self::things()->operation(self::CREATE, [M::query('pagesize')], ['pageSize' => M::int()])->toArray(),
                self::in(self::CREATE), self::CREATE, 'The arguments [pageSize] and [pagesize] are one name in Go or Rust',
            ],
            'argumentNameNotIdentifier: a body member' => [
                UncoveredReason::ArgumentNameNotIdentifier,
                self::things()->operation(self::CREATE, body: ['2fa_code' => M::string()])->toArray(),
                self::in(self::CREATE), self::CREATE, 'would be named [2faCode], which is not an identifier',
            ],
            'argumentNameNotIdentifier: the name a hint gives' => [
                UncoveredReason::ArgumentNameNotIdentifier, $item, self::in(self::ITEM) + self::hint(self::ITEM, ['resource' => ['parameters' => ['id' => 'thing-id']]]), self::ITEM, 'would be named [thing-id], which is not an identifier',
            ],
            'reservedArgumentName: a path argument' => [
                UncoveredReason::ReservedArgumentName,
                self::things()->operation('GET /things/{method}', [M::path('method')])->toArray(),
                self::in('GET /things/{method}'), 'GET /things/{method}', 'The path argument [method] would be the PHP property [method]',
            ],
            'reservedArgumentName: the name a hint gives a path argument' => [
                UncoveredReason::ReservedArgumentName, $item, self::in(self::ITEM) + self::hint(self::ITEM, ['pathParams' => ['id' => 'config']]), self::ITEM, 'The path argument [id] would be the PHP property [config]',
            ],
            'reservedArgumentName: a query argument' => [
                UncoveredReason::ReservedArgumentName,
                self::things()->operation(self::LIST, [M::query('query')])->toArray(),
                self::in(self::LIST), self::LIST, 'The query argument [query] would be the PHP property [query]',
            ],
            'reservedArgumentName: a query argument PHP would take for the class of its response' => [
                UncoveredReason::ReservedArgumentName,
                self::things()->operation(self::LIST, [M::query('response')])->toArray(),
                self::in(self::LIST), self::LIST, 'The query argument [response] would be the PHP property [response]',
            ],
            'reservedArgumentName: a path argument named body on a request that has a body' => [
                UncoveredReason::ReservedArgumentName,
                self::things()->operation('PUT /things/{body}', [M::path('body')], body: ['name' => M::string()])->toArray(),
                self::in('PUT /things/{body}'), 'PUT /things/{body}', 'The path argument [body] would be the PHP property [body]',
            ],
            'reservedArgumentName: a query argument named body on a request that has a body' => [
                UncoveredReason::ReservedArgumentName,
                self::things()->operation(self::CREATE, [M::query('body')], body: ['name' => M::string()])->toArray(),
                self::in(self::CREATE), self::CREATE, 'The query argument [body] would be the PHP property [body]',
            ],
            'reservedArgumentName: a body member PHP does not rename' => [
                UncoveredReason::ReservedArgumentName,
                self::things()->operation(self::CREATE, body: ['tries' => M::int(), 'name' => M::string()])->toArray(),
                self::in(self::CREATE), self::CREATE, 'The body member [tries] would be the PHP property [tries]',
            ],
            'reservedArgumentName: a multipart part PHP does not rename' => [
                UncoveredReason::ReservedArgumentName,
                self::things()->operation('POST /uploads', body: ['file' => M::string(), 'delay' => M::int()], meta: ['multipart' => true, 'multipartFile' => 'file'])->toArray(),
                self::in('POST /uploads'), 'POST /uploads', 'The multipart part [delay] would be the PHP property [delay]',
            ],
            'reservedArgumentName: a query argument PHP renames nowhere' => [
                UncoveredReason::ReservedArgumentName,
                self::things()->operation(self::LIST, [M::query('retry_interval')])->toArray(),
                self::in(self::LIST), self::LIST, 'The query argument [retry_interval] would be the PHP property [retryInterval]',
            ],
            'reservedArgumentName: the static property of the PHP request' => [
                UncoveredReason::ReservedArgumentName,
                self::things()->operation('GET /things/{macros}', [M::path('macros')])->toArray(),
                self::in('GET /things/{macros}'), 'GET /things/{macros}', 'The path argument [macros] would be the PHP property [macros]',
            ],
            'reservedArgumentName: a query family' => [
                UncoveredReason::ReservedArgumentName,
                self::things()->operation(self::LIST, [M::query('headers[accept]')])->toArray(),
                self::in(self::LIST), self::LIST, 'The query family [headers] would be the PHP property [headers]',
            ],
            'reservedArgumentName: the whole body' => [
                UncoveredReason::ReservedArgumentName,
                self::things()->operation(self::CREATE, body: ['name' => M::string()])->toArray(),
                self::in(self::CREATE) + self::hint(self::CREATE, ['collapseBody' => 'body']), self::CREATE, 'The whole body would be the PHP property [body]',
            ],
            'familyNameTaken: an argument already has the name' => [
                UncoveredReason::FamilyNameTaken,
                self::things()->operation(self::LIST, [M::query('filter'), M::query('filter[name]')])->toArray(),
                self::in(self::LIST), self::LIST, 'The query family [filter] would be the argument [filter], which the request already has',
            ],
            'familyNameTaken: two prefixes that are one name' => [
                UncoveredReason::FamilyNameTaken,
                self::things()->operation(self::LIST, [M::query('sort_by[name]'), M::query('sortBy[age]')])->toArray(),
                self::in(self::LIST), self::LIST, 'The query families [sort_by] and [sortBy] are both the argument [sortBy]',
            ],
            'collapseNameTaken' => [
                UncoveredReason::CollapseNameTaken,
                self::things()->operation('POST /things/{id}', [M::path('id')], ['name' => M::string()])->toArray(),
                self::in('POST /things/{id}') + self::hint('POST /things/{id}', ['collapseBody' => 'id']), 'POST /things/{id}', 'collapseBody names the body [id], which is a path argument',
            ],
            'bodyWireIsPlaceholder: a member a hint has renamed the path argument away from' => [
                UncoveredReason::BodyWireIsPlaceholder,
                self::things()->operation('POST /things/{thing_id}', [M::path('thing_id')], ['thing_id' => M::string()])->toArray(),
                self::in('POST /things/{thing_id}') + self::hint('POST /things/{thing_id}', ['pathParams' => ['thing_id' => 'thing']]),
                'POST /things/{thing_id}', 'The body argument [thingId] is sent as [thing_id], which the path interpolates',
            ],
            'bodyWireIsPlaceholder: a member PHP renames away from the path argument of its name' => [
                UncoveredReason::BodyWireIsPlaceholder,
                self::things()->operation('PUT /things/{connector}', [M::path('connector')], ['connector' => M::string()])->toArray(),
                self::in('PUT /things/{connector}'), 'PUT /things/{connector}', 'The body argument [connectorField] is sent as [connector], which the path interpolates',
            ],
            'multipartFileMissing' => [
                UncoveredReason::MultipartFileMissing,
                self::things()->operation(self::CREATE, body: ['title' => M::string()], meta: ['multipart' => true, 'multipartFile' => 'upload'])->toArray(),
                self::in(self::CREATE), self::CREATE, 'multipartFile names [upload], which is not a body argument',
            ],
            'hintNamesNoArgument: pathParams' => [
                UncoveredReason::HintNamesNoArgument, $list, self::in(self::LIST) + self::hint(self::LIST, ['pathParams' => ['id' => 'thing']]), self::LIST, 'pathParams renames [id], which the path does not interpolate',
            ],
            'hintNamesNoArgument: bind' => [
                UncoveredReason::HintNamesNoArgument, $list, self::in(self::LIST) + self::hint(self::LIST, ['resource' => ['bind' => ['async' => true]]]), self::LIST, 'bind names [async], which is not an argument a method can fix',
            ],
            'hintNamesNoArgument: bind names the file' => [
                UncoveredReason::HintNamesNoArgument, $upload, self::in(self::CREATE) + self::hint(self::CREATE, ['resource' => ['bind' => ['file' => 'cover.png']]]), self::CREATE, 'bind names [file], which is not an argument a method can fix',
            ],
            'hintNamesNoArgument: parameters' => [
                UncoveredReason::HintNamesNoArgument, $list, self::in(self::LIST) + self::hint(self::LIST, ['resource' => ['parameters' => ['id' => 'thing']]]), self::LIST, 'parameters renames [id], which is not an argument of the request',
            ],
            'variantRenamesArgument' => [
                UncoveredReason::VariantRenamesArgument, $item,
                self::in(self::ITEM) + self::hint(self::ITEM, ['resource' => ['variants' => [['raw' => 'findThing', 'parameters' => ['id' => 'thing']]]]]),
                self::ITEM, 'Its variant 1 names the argument [id] as [thing]',
            ],
            'requestNameTwice' => [
                UncoveredReason::RequestNameTwice,
                self::things()->operation(self::LIST)->operation('GET /api/things')->toArray(),
                self::in(self::LIST, 'GET /api/things'), 'GET /api/things', 'Its request class is [ListThing], which [GET /things] already is in [Things]',
            ],
            'typedNameWithoutTypedMethod: typed' => [
                UncoveredReason::TypedNameWithoutTypedMethod, $list, self::in(self::LIST) + self::hint(self::LIST, ['resource' => ['typed' => 'all']]), self::LIST, 'names a typed method, and PHP has none',
            ],
            'typedNameWithoutTypedMethod: typedAliases' => [
                UncoveredReason::TypedNameWithoutTypedMethod, $list, self::in(self::LIST) + self::hint(self::LIST, ['resource' => ['typedAliases' => ['every']]]), self::LIST, 'names a typed method, and PHP has none',
            ],
            'resultType: not a map' => [
                UncoveredReason::ResultType, $list, self::in(self::LIST) + self::hint(self::LIST, ['resource' => ['result' => 'data']]), self::LIST, 'Its result hint is not a map',
            ],
            'resultType: a type PHP does not project' => [
                UncoveredReason::ResultType, $list, self::in(self::LIST) + self::hint(self::LIST, ['resource' => ['result' => ['type' => 'int']]]), self::LIST, 'PHP projects array and string only',
            ],
            'resultType: an empty path' => [
                UncoveredReason::ResultType, $list, self::in(self::LIST) + self::hint(self::LIST, ['resource' => ['result' => ['path' => '']]]), self::LIST, 'The path of its result hint is not a non-empty string',
            ],
            'resultType: a required member that is not a string' => [
                UncoveredReason::ResultType, $list, self::in(self::LIST) + self::hint(self::LIST, ['resource' => ['result' => ['required' => ['id', 7]]]]), self::LIST, 'are not all non-empty strings',
            ],
            'genericRefusal' => [
                UncoveredReason::GenericRefusal,
                self::things()->record('ErrorData', ['message' => M::string()])->operation(self::CREATE, meta: ['errors' => $error])->toArray(),
                self::in(self::CREATE), self::CREATE, 'Its 422 refusal [ErrorData] requires no member but generic error keys',
            ],

            // Names that are equal once Go or Rust has cased them.
            'methodNameTwice' => [
                UncoveredReason::MethodNameTwice,
                self::things()->operation(self::LIST)->operation('GET /widgets')->toArray(),
                self::in(self::LIST, 'GET /widgets') + ['requests' => [self::LIST => ['resource' => ['raw' => 'fetchAll']], 'GET /widgets' => ['resource' => ['raw' => 'fetch_all']]]],
                'GET /widgets', 'Its method [fetch_all] and the method [fetchAll] of [Things] are one name in Go or Rust',
            ],
            'typeNameTwice' => [
                UncoveredReason::TypeNameTwice,
                M::make()->record('ThingData', ['twin' => M::ref('Thing_Data')])->record('Thing_Data', ['id' => M::string()])->operation(self::LIST, returns: M::ref('ThingData'))->toArray(),
                self::in(self::LIST), self::LIST, 'The components [ThingData] and [Thing_Data], which it reaches, are both the type [Thing_Data]',
            ],
            'fieldNameTwice: two fields' => [
                UncoveredReason::FieldNameTwice,
                M::make()->record('Thing', ['created_at' => M::string(), 'createdAt' => M::string()])->operation(self::LIST, returns: M::ref('Thing'))->toArray(),
                self::in(self::LIST), self::LIST, 'The fields [created_at] and [createdAt] of [Thing], which it reaches, are one name',
            ],
            'fieldNameTwice: nothing to name it by' => [
                UncoveredReason::FieldNameTwice,
                M::make()->record('Thing', ['_' => M::string()])->operation(self::LIST, returns: M::ref('Thing'))->toArray(),
                self::in(self::LIST), self::LIST, 'The field [_] of [Thing], which it reaches, has no letter or digit',
            ],
            'enumCaseTwice: two cases' => [
                UncoveredReason::EnumCaseTwice,
                self::things()->enum('Status', ['in-progress', 'in_progress'])->operation(self::LIST, [M::query('status', M::optional(M::ref('Status')))])->toArray(),
                self::in(self::LIST), self::LIST, 'The cases [in-progress] and [in_progress] of [Status], which it reaches, are one name',
            ],
            'enumCaseTwice: nothing to name it by' => [
                UncoveredReason::EnumCaseTwice,
                self::things()->enum('Status', ['ok', '-'])->operation(self::LIST, [M::query('status', M::optional(M::ref('Status')))])->toArray(),
                self::in(self::LIST), self::LIST, 'of [Status], which it reaches, has no letter or digit',
            ],
            'inputNameIsTypeName' => [
                UncoveredReason::InputNameIsTypeName,
                M::make()->record('ThingsListThingInput', ['id' => M::string()])->operation(self::LIST, [M::query('q')], returns: M::ref('ThingsListThingInput'))->toArray(),
                self::in(self::LIST), self::LIST, 'Its Go input would be [ThingsListThingInput], which is the type of the component [ThingsListThingInput]',
            ],
        ];
    }

    private static function things(): M
    {
        return M::make()->record('Thing', ['id' => M::string(), 'name' => M::string()]);
    }

    /**
     * @return array{domains: array<string, list<string>>}
     */
    private static function in(string ...$keys): array
    {
        return ['domains' => ['Things' => array_values($keys)]];
    }

    /**
     * @param  array<string, mixed>  $hint
     * @return array{requests: array<string, array<string, mixed>>}
     */
    private static function hint(string $key, array $hint): array
    {
        return ['requests' => [$key => $hint]];
    }

    /**
     * @param  array<string, mixed>  $model
     * @return array<string, mixed>
     */
    private static function withoutMeta(array $model, string $key): array
    {
        unset($model['operations'][0]['meta'][$key]);

        return $model;
    }
}
