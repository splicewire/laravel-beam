<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot\Go;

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
 * A surface built by hand to hold what the flagship fixture and the things kit do not, so the Go emitter's every
 * branch is written once and the Go tools read it (`composer polyglot:go-client`).
 *
 * It is a surface and not a model on purpose. The emitter takes a surface, and some of what it can write the resolver
 * does not produce today: a required query argument, an int path argument, a default that is an enum case. Those
 * branches are still code that is committed, so they are still formatted, compiled and vetted here, and the behaviour
 * test beside this file (`behaviour/stress_test.go`) sends them.
 *
 * What it holds: a record that refers to itself directly (boxed) and through a list; an int-backed enum with a
 * negative case; names that are Go keywords, predeclared identifiers, the packages a generated file imports and the
 * names a generated function uses for itself; names that start with a digit and names with an initialism; a record
 * with fields named for the two methods a record can have, and with wire keys of every character a struct tag
 * carries; a bound path argument, bound body members and a bound required field; echo members of a string and of an
 * int; every collapsed body; every multipart helper; two refusals on one request; a constant of each scalar type as a
 * default; a required list and a required map in a body; methods named for the standard interfaces `go vet` leaves
 * alone; and docs with everything `gofmt` rewrites in a comment.
 */
final class StressSurface
{
    private const DOC = <<<'MD'
        A node of the tree.

        Holds [brackets], a <role> tag, an arrow → and a dash —.
        See https://example.test/nodes_and_more?page=1.

            indented four spaces
        {TAB}and a tab

        - a list item
        continued lazily
            - an over-indented child
        - another item
              continued too far in

        1. a numbered item
        continued lazily too

        ```php
        $node->children[0];
        ```

        An unmatched ` backtick, a `matched` span and ``a `nested` one``.

        Shape Of A Node

        It is ''quoted'', `````fenced````` and a [link] with [another one][brackets].

        # A heading

        #not a heading
        {BLANK}
        +build ignore
        go:build ignore and //go:build ignore

        */ and /* are comment marks, and so is //.

        [brackets]: https://example.test/brackets
        [unused]: https://example.test/unused
        MD;

    /** Names Go keeps for itself or that a generated file already uses. A caller reaches each as a field. */
    private const HAZARDS = [
        'type', 'func', 'go', 'range', 'select', 'chan', 'map', 'interface', 'string', 'error', 'nil', 'true', 'len',
        'ctx', 'err', 'found', 'input', 'request', 'response', 's', 'context', 'json', 'runtime', '2fa', 'id', 'url',
        'api_url', 'user_id', 'http_uri', 'marshal_json',
    ];

    public static function surface(): Surface
    {
        $string = SurfaceType::of(TypeKind::String);
        $uuid = SurfaceType::of(TypeKind::Uuid);
        $int = SurfaceType::of(TypeKind::Int);
        $float = SurfaceType::of(TypeKind::Float);
        $bool = SurfaceType::of(TypeKind::Bool);
        $json = SurfaceType::of(TypeKind::Json);
        $shade = new SurfaceType(TypeKind::Enum, null, 'Shade');
        $rank = new SurfaceType(TypeKind::Enum, null, 'Rank');
        $node = new SurfaceType(TypeKind::Record, null, 'Node');
        $strings = new SurfaceType(TypeKind::MapOf, $string);
        $long = 'TheLongestRecordNameAnyoneWouldEverThinkToGiveToARecord';
        $doc = str_replace(['{TAB}', '{BLANK}'], ["\t", " \t "], self::DOC);

        $types = [
            new RecordType('Node', 'NodeData', [
                new RecordField('id', $uuid, 'The node\'s id.'),
                new RecordField('type', $shade, "The node's `type`.\n\nA second paragraph."),
                new RecordField('self', self::optional($string)),
                new RecordField('2fa', $bool),
                new RecordField('children', self::listOf($node)),
                new RecordField('parent', self::optional(new SurfaceType(TypeKind::Record, null, 'Node', true))),
                new RecordField('twin', new SurfaceType(TypeKind::Record, null, 'Leaf', true)),
                new RecordField('meta', new SurfaceType(TypeKind::MapOf, $json)),
                new RecordField('scores', self::optional(new SurfaceType(TypeKind::MapOf, $float))),
                new RecordField('created_at', SurfaceType::of(TypeKind::Timestamp)),
                new RecordField('weight', $float),
                new RecordField('count', $int),
                new RecordField('rank', self::optional($rank)),
                new RecordField('anything', $json),
                new RecordField('grid', self::listOf(self::listOf($int))),
            ], $doc),
            new RecordType('Leaf', 'LeafData', [
                new RecordField('node', self::optional($node)),
            ]),
            new RecordType('Problem', 'ProblemData', [
                new RecordField('code', $string),
                new RecordField('detail', self::optional($string)),
            ], 'Why a request was refused.'),
            new RecordType('Empty', 'EmptyData', []),
            new RecordType($long, 'LongData', [
                new RecordField('the_longest_field_name_anyone_would_ever_think_to_give', self::optional(new SurfaceType(
                    TypeKind::MapOf,
                    self::listOf(new SurfaceType(TypeKind::Record, null, $long)),
                ))),
            ]),
            new RecordType('Hazard', 'HazardData', [
                new RecordField('$id', $string, 'The key begins with a character no Go name has.'),
                new RecordField('error', $string),
                new RecordField('marshal_json', self::optional($string)),
                new RecordField('api_url', $string),
                new RecordField('user_id', self::optional($uuid)),
                new RecordField('http_uri', $string),
                new RecordField('type', $string),
                new RecordField('func', $string),
                new RecordField('a b', $string, $doc),
                new RecordField('x!#$%&()*+-./:;<=>?@[]^_{|}~y', $string),
                new RecordField('tags', self::optional(self::listOf($string))),
                new RecordField('extra', self::optional($json)),
                new RecordField('items', self::listOf($string)),
            ], "Shape Of A Hazard\n\n[unused]: https://example.test/unused"),
        ];

        $enums = [
            new EnumType('Shade', 'ShadeEnum', 'string', [
                'red', 'dark-blue', 'unknown', 'self', '15x', 'None', 'crate', 'a.b/c d', 'type', 'nil', 'api_url', "naïve \"q\" \\ \n",
            ]),
            new EnumType('Rank', 'RankEnum', 'int', [1, 2, 3, 30, -5, 0]),
        ];

        $id = self::path('id', $string);
        $problems = [new Refusal('409', 'Problem', []), new Refusal('422', 'Problem', ['code', 'detail'])];

        $list = new Request('GET /nodes', 'GET', '/nodes', 'ListNode', [], [
            self::query('scope', $string, required: true, doc: 'Which nodes; see <https://example.test/scopes>.'),
            self::query('tags', self::listOf($string), required: true),
            new Arg('where', 'where', $strings, true, null, ArgLocation::QueryFamily),
            self::query('kind', $shade, 'dark-blue'),
            self::query('limit', $int, 25),
            self::query('ratio', $float, 0.5),
            self::query('deep', $bool, true),
            self::query('rank', $rank, 2),
            self::query('ids', self::listOf($uuid)),
            self::query('levels', self::listOf($int), []),
            new Arg('filter', 'filter', $strings, false, [], ArgLocation::QueryFamily, null, ['kind', 'owner']),
            self::query('cursor', $string),
        ], new Body(BodyKind::None));

        $get = new Request('GET /nodes/{node}/{position}/{shade}/{rank}', 'GET', '/nodes/{node}/{position}/{shade}/{rank}', 'GetNode', [
            self::path('node', $uuid),
            self::path('position', $int),
            self::path('shade', $shade),
            self::path('rank', $rank),
        ], [], new Body(BodyKind::None));

        $create = new Request('POST /nodes', 'POST', '/nodes', 'CreateNode', [], [], self::json([
            self::body('name', $string, required: true),
            self::body('kind', $shade, required: true),
            self::body('count', $int, required: true),
            self::body('children', self::listOf($node), required: true),
            self::body('labels', $strings, required: true),
            self::body('priority', $rank, unset: 2),
            self::body('size', $int, unset: 10),
            self::body('ratio', $float, unset: 1.5),
            self::body('strict', $bool, unset: false),
            self::body('label', $string, unset: "naïve ✓ \"q\" \\ \n", doc: 'What to call it.'),
            self::body('meta', $json, unset: ['a' => 1, 'b' => ['c' => 1.0]]),
            self::body('rows', self::listOf($json), unset: []),
            self::body('parent', $node),
            self::body('weights', new SurfaceType(TypeKind::MapOf, $float)),
            self::body('stamp', SurfaceType::of(TypeKind::Timestamp)),
        ]));

        $replace = new Request('PUT /nodes/{id}', 'PUT', '/nodes/{id}', 'ReplaceNode', [$id], [], new Body(BodyKind::Collapsed, [
            self::body('request', $node, required: true),
        ]));

        $patch = new Request('PATCH /nodes/{id}', 'PATCH', '/nodes/{id}', 'PatchNode', [$id], [], new Body(BodyKind::Collapsed, [
            self::body('changes', $json, unset: ['touched' => true]),
        ]));

        $bulk = new Request('POST /nodes/bulk', 'POST', '/nodes/bulk', 'BulkNode', [], [], new Body(BodyKind::Collapsed, [
            self::body('nodes', self::listOf($node), required: true),
        ]));

        $index = new Request('PUT /nodes/index', 'PUT', '/nodes/index', 'IndexNode', [], [], new Body(BodyKind::Collapsed, [
            self::body('entries', $strings, required: true),
        ]));

        $touch = new Request('POST /nodes/{input}/touch/{request}', 'POST', '/nodes/{input}/touch/{request}', 'TouchNode', [
            self::path('input', $string),
            self::path('request', $int),
        ], [], new Body(BodyKind::Json, [self::body('note', $string)], [
            new BodyMember('input', 'input', true),
            new BodyMember('request', 'request', true),
            new BodyMember('note', 'note'),
        ]));

        $upload = new Request('POST /nodes/{id}/files', 'POST', '/nodes/{id}/files', 'UploadNode', [$id], [], new Body(BodyKind::Multipart, [
            self::part('file', SurfaceType::of(TypeKind::File), required: true),
            self::part('caption', $string),
            self::part('mode', $string, unset: 'fast'),
            self::part('level', $int, required: true),
            self::part('kind', $shade, unset: 'red'),
            self::part('kinds', self::listOf($shade), required: true),
            self::part('ratios', self::listOf($float), unset: []),
            self::part('extra', self::listOf($json), required: true),
            self::part('more', self::listOf($json)),
        ], [
            new BodyMember('id', 'id', true),
            new BodyMember('file', 'file'),
            new BodyMember('caption', 'caption'),
            new BodyMember('mode', 'mode'),
            new BodyMember('level', 'level'),
            new BodyMember('kind', 'kind'),
            new BodyMember('kinds', 'kinds'),
            new BodyMember('ratios', 'ratios'),
            new BodyMember('extra', 'extra'),
            new BodyMember('more', 'more'),
        ], 'file'));

        $link = new Request('GET /nodes/{id}/link', 'GET', '/nodes/{id}/link', 'LinkNode', [$id], [], new Body(BodyKind::None));
        $delete = new Request('DELETE /nodes/{id}', 'DELETE', '/nodes/{id}', 'DeleteNode', [$id], [], new Body(BodyKind::None));

        $deep = new Request('GET /a/{a}/b/{b}/c/{c}/d/{d}/e/{e}/f/{f}/g/{g}', 'GET', '/a/{a}/b/{b}/c/{c}/d/{d}/e/{e}/f/{f}/g/{g}', 'DeepNode', array_map(
            static fn (string $name): Arg => self::path($name, $string),
            ['a', 'b', 'c', 'd', 'e', 'f', 'g'],
        ), [], new Body(BodyKind::None));

        $wide = new Request('POST /wide', 'POST', '/wide', 'WideNode', [], [], self::json(array_map(
            static fn (string $name): Arg => self::body($name, $string, required: true),
            ['one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight'],
        )));

        $raw = new Returns(ReturnsKind::Raw);
        $one = new Returns(ReturnsKind::Record, 'Node');
        $many = new Returns(ReturnsKind::RecordList, 'Node');

        $nodes = new Service('Nodes', [
            new Method('list', $list, [], $many, [], "Lists nodes. */ /// #[derive(Debug)]\n\n~~~\na tilde fence, never closed"),
            new Method('listDeep', $list, ['scope' => 'all', 'deep' => true, 'kind' => 'red', 'limit' => 5, 'ratio' => 2, 'rank' => 30], $many, [], ''),
            new Method('get', $get, [], $one, [], 'One node.'),
            new Method('getFirstRed', $get, ['position' => 1, 'shade' => 'red', 'rank' => 3], $one, [], ''),
            new Method('create', $create, [], $one, $problems, $doc),
            new Method('createStrict', $create, ['strict' => true, 'size' => 3, 'ratio' => 0.25, 'priority' => 1, 'label' => 'x'], $one, $problems, ''),
            new Method('createFixed', $create, ['name' => 'fixed', 'kind' => 'dark-blue', 'count' => 7], $one, $problems, ''),
            new Method('replace', $replace, [], $one, [], ''),
            new Method('patch', $patch, [], $raw, [], ''),
            new Method('bulk', $bulk, [], $many, [], ''),
            new Method('index', $index, [], $raw, [], ''),
            new Method('touch', $touch, [], new Returns(ReturnsKind::Json, null, null, ['ok']), [], ''),
            new Method('upload', $upload, [], $raw, [], ''),
            new Method('uploadFast', $upload, ['mode' => 'fast', 'level' => 2], $raw, [], ''),
            new Method('link', $link, [], new Returns(ReturnsKind::String), [], ''),
            new Method('linkUrl', $link, [], new Returns(ReturnsKind::String, null, 'data.url'), [], ''),
            new Method('delete', $delete, [], $raw, [], ''),
            new Method('deep', $deep, [], $raw, [], ''),
            new Method('wide', $wide, [], new Returns(ReturnsKind::Json), [], ''),
        ]);

        $type = new Request('GET /select/type', 'GET', '/select/type', 'Type', [], [], new Body(BodyKind::None));
        $loop = new Request('POST /select/loop', 'POST', '/select/loop', 'Loop', [], [], self::json(array_map(
            static fn (string $name): Arg => self::body($name, $string),
            self::HAZARDS,
        )));

        $taken = ['type', 'func', 'string', 'error', 'nil', 'len', 'ctx', 'err', 'found', 'response', 's', 'context', 'json', 'runtime', '2fa', 'user_id', 'new'];
        $route = '/select/'.implode('/', array_map(static fn (string $name): string => '{'.$name.'}', $taken));
        $pick = new Request("GET {$route}", 'GET', $route, 'Pick', array_map(
            static fn (string $name): Arg => self::path($name, $string),
            $taken,
        ), [self::query('input', $string)], new Body(BodyKind::None));

        // The first eleven are Go's own words; the rest are the methods of the standard interfaces `go vet` checks
        // only on a type that is an error or by the type of a first argument, which a service's method never has.
        $select = new Service('Select', [
            ...array_map(
                static fn (string $name): Method => new Method($name, $type, [], $raw, [], ''),
                ['type', 'default', 'func', 'go', 'range', 'string', 'error', 'len', 'new', 'init', 'main', 'is', 'as', 'unwrap', 'seek', 'format', 'scan', 'readFrom', 'writeTo', 'do', 'close'],
            ),
            new Method('loop', $loop, [], $raw, [], ''),
            new Method('pick', $pick, [], new Returns(ReturnsKind::Json, null, 'data', ['ok']), [], ''),
        ]);

        $clients = new Service('OAuth2Clients', [
            new Method('list', new Request('GET /oauth2/clients', 'GET', '/oauth2/clients', 'ListOAuth2Client', [], [], new Body(BodyKind::None)), [], new Returns(ReturnsKind::Json, null, 'data'), [], ''),
        ]);

        $key = new Request('GET /api-keys/{key_id}/{uuid}/{apiUrl}', 'GET', '/api-keys/{key_id}/{uuid}/{apiUrl}', 'GetApiKeyById', [
            self::path('key_id', $string),
            self::path('uuid', $uuid),
            self::path('apiUrl', $string),
        ], [], new Body(BodyKind::None));

        $keys = new Service('ApiKeys', [
            new Method('getById', $key, [], new Returns(ReturnsKind::Record, 'Hazard'), [], ''),
            new Method('getHttpUrl', $key, [], new Returns(ReturnsKind::String, null, 'data.http_url'), [], ''),
        ]);

        return new Surface(SurfaceResolver::CONTRACT, [$nodes, $select, $clients, $keys], $types, $enums, ['Problem', 'Hazard']);
    }

    private static function optional(SurfaceType $inner): SurfaceType
    {
        return new SurfaceType(TypeKind::Optional, $inner);
    }

    private static function listOf(SurfaceType $inner): SurfaceType
    {
        return new SurfaceType(TypeKind::ListOf, $inner);
    }

    private static function path(string $name, SurfaceType $type): Arg
    {
        return new Arg($name, $name, $type, true, null, ArgLocation::Path);
    }

    private static function query(string $name, SurfaceType $type, mixed $unset = null, bool $required = false, ?string $doc = null): Arg
    {
        return new Arg($name, $name, $type, $required, $unset, ArgLocation::Query, $doc);
    }

    private static function body(string $name, SurfaceType $type, bool $required = false, mixed $unset = null, ?string $doc = null): Arg
    {
        return new Arg($name, $name, $type, $required, $unset, ArgLocation::Body, $doc);
    }

    private static function part(string $name, SurfaceType $type, bool $required = false, mixed $unset = null): Arg
    {
        return new Arg($name, $name, $type, $required, $unset, ArgLocation::Part);
    }

    /**
     * A JSON body with a member for each argument, under the argument's own name.
     *
     * @param  list<Arg>  $args
     */
    private static function json(array $args): Body
    {
        return new Body(BodyKind::Json, $args, array_map(static fn (Arg $arg): BodyMember => new BodyMember($arg->wire, $arg->name), $args));
    }
}
