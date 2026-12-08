<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Splicewire\Beam\Codegen\Polyglot\Parity\PhpClientReader;
use Splicewire\Beam\Codegen\Polyglot\Parity\SurfaceParity;
use Splicewire\Beam\Codegen\Polyglot\Parity\UnreadablePhpClient;
use Splicewire\Beam\Codegen\Polyglot\SurfaceResolver;
use Splicewire\Beam\Tests\Codegen\Polyglot\PolyglotModel as M;

/**
 * The reader is the PHP half of the comparison: it takes what the PHP generator wrote and says what each request
 * class sends and what each resource method does with it.
 *
 * It reads a fixed set of shapes. PHP in any other shape stops it, naming the file, because a shape it guessed at
 * would be a comparison that passes without having looked. Every case below takes the client the real generator
 * writes for {@see ThingsKit} and changes one piece of it into PHP the generator does not write.
 *
 * A query, a multipart part and the call a method forwards with are read whole, so each has a case for every piece
 * of it: PHP that sends something else stops the reader instead of giving the facts of the PHP it resembles.
 */
class PhpClientReaderTest extends TestCase
{
    public function test_a_request_class_is_read_whole(): void
    {
        $requests = PhpClientReader::read(self::client())->requests;
        $param = fn (string $name, string $type, bool $hasDefault = false, mixed $default = null): array => ['name' => $name, 'type' => $type, 'hasDefault' => $hasDefault, 'default' => $default];
        $member = fn (string $wire, string $part = 'value', bool $bool = false): array => ['wire' => $wire, 'accessor' => $wire, 'part' => $part, 'bool' => $bool];

        $this->assertSame([
            'verb' => 'GET',
            'path' => '/things',
            'params' => [$param('q', '?string', true), $param('page', '?int', true, 1), $param('perPage', '?int', true), $param('archived', '?bool', true), $param('filter', 'array', true, [])],
            'body' => 'none',
            'members' => [],
            'collapsed' => null,
            'query' => ['q' => 'q', 'page' => 'page', 'perPage' => 'perPage', 'archived' => 'archived'],
            'families' => ['filter' => 'filter'],
        ], $requests['Things/ListThing'], 'a query, with a declared default and a family');

        $this->assertSame([
            'verb' => 'POST',
            'path' => '/things/{id}',
            'params' => [$param('id', 'string'), $param('name', '?string', true)],
            'body' => 'json',
            'members' => [$member('id'), $member('name')],
            'collapsed' => null,
            'query' => [],
            'families' => [],
        ], $requests['Things/UpdateThing'], 'a JSON body that repeats the path argument');

        $this->assertSame([
            'verb' => 'POST',
            'path' => '/things/{id}/import',
            'params' => [$param('id', 'string'), $param('payload', 'array', true, [])],
            'body' => 'collapsed',
            'members' => [],
            'collapsed' => 'payload',
            'query' => [],
            'families' => [],
        ], $requests['Things/ImportThing'], 'a body that is one argument');

        $this->assertSame([
            'verb' => 'POST',
            'path' => '/uploads',
            'params' => [$param('file', 'mixed'), $param('fileName', 'string'), $param('title', '?string', true), $param('tags', 'array'), $param('public', 'bool')],
            'body' => 'multipart',
            'members' => [$member('file', 'file'), $member('title', 'scalar'), $member('tags', 'list'), $member('public', 'scalar', true)],
            'collapsed' => null,
            'query' => [],
            'families' => [],
        ], $requests['Uploads/CreateUpload'], 'a multipart body: the file, a scalar, a list and a boolean');

        $this->assertSame('/things/{thingId}', $requests['Things/GetThing']['path'], 'a placeholder is named by the property that fills it');
    }

    public function test_a_resource_method_is_read_whole(): void
    {
        $methods = array_column(PhpClientReader::read(self::client())->methods['Things'], null, 'raw');
        $param = fn (string $name, string $type, bool $hasDefault = false, mixed $default = null): array => ['name' => $name, 'type' => $type, 'hasDefault' => $hasDefault, 'default' => $default];
        $variable = fn (string $name): array => ['kind' => 'variable', 'name' => $name, 'wire' => null, 'value' => null, 'optional' => false];
        $payload = fn (string $wire, bool $optional = false): array => ['kind' => 'payload', 'name' => 'payload', 'wire' => $wire, 'value' => null, 'optional' => $optional];

        $this->assertSame(
            ['listResponse', 'getThing', 'createResponse', 'updateThing', 'replaceResponse', 'publishThing', 'publishNowResponse', 'importThing', 'exportThing', 'deleteThing'],
            array_keys($methods),
            'one entry for each method that sends a request, in the order of the class; a second name for a typed method is not one',
        );
        $this->assertSame(
            [
                'raw' => 'deleteThing', 'typed' => null, 'request' => 'Things/DeleteThing',
                'params' => [$param('id', 'string')], 'typedParams' => null,
                'arguments' => [$variable('id')],
                'returns' => 'none', 'projection' => null, 'refusals' => [],
            ],
            $methods['deleteThing'],
            'a raw method alone: its own parameters, and what it passes the constructor',
        );
        $listed = [$param('q', '?string', true), $param('page', '?int', true, 1), $param('perPage', '?int', true), $param('archived', '?bool', true), $param('filter', 'array', true, [])];
        $this->assertSame(
            [
                'raw' => 'listResponse', 'typed' => 'list', 'request' => 'Things/ListThing',
                'params' => $listed, 'typedParams' => $listed,
                'arguments' => [$variable('q'), $variable('page'), $variable('perPage'), $variable('archived'), $variable('filter')],
                'returns' => 'list', 'projection' => null, 'refusals' => [],
            ],
            $methods['listResponse'],
            'a typed method that reads a list, with the parameters it takes and passes on',
        );
        $created = [$param('name', 'string'), $param('note', '?string', true), $param('tags', 'array'), $param('weight', '?int', true)];
        $this->assertSame(
            [
                'raw' => 'createResponse', 'typed' => 'create', 'request' => 'Things/CreateThing',
                'params' => $created, 'typedParams' => $created,
                'arguments' => [$variable('name'), $variable('note'), $variable('tags'), $variable('weight')],
                'returns' => 'one', 'projection' => null, 'refusals' => [422 => ['code', 'detail']],
            ],
            $methods['createResponse'],
            'a typed method that dispatches a declared refusal',
        );
        $this->assertSame(
            [
                'raw' => 'replaceResponse', 'typed' => 'replace', 'request' => 'Things/NoteThing',
                'params' => [$param('id', 'string'), $param('payload', 'array')], 'typedParams' => [$param('id', 'string'), $param('payload', 'array')],
                'arguments' => [$variable('id'), $payload('name'), $payload('note', optional: true)],
                'returns' => 'one', 'projection' => null, 'refusals' => [],
            ],
            $methods['replaceResponse'],
            'a body taken as one payload argument: a member that must be there, and one sent as null when left out',
        );
        $this->assertSame(
            [
                'raw' => 'publishNowResponse', 'typed' => 'publishNow', 'request' => 'Things/PublishThing',
                'params' => [$param('thing', 'string'), $param('mode', '?string', true)], 'typedParams' => [$param('thing', 'string'), $param('mode', '?string', true)],
                'arguments' => [$variable('thing'), $variable('mode'), ['kind' => 'constant', 'name' => null, 'wire' => null, 'value' => false, 'optional' => false]],
                'returns' => 'one', 'projection' => null, 'refusals' => [],
            ],
            $methods['publishNowResponse'],
            'a variant, with a renamed parameter and a fixed argument',
        );
        $this->assertSame(
            [
                'raw' => 'exportThing', 'typed' => 'exportUrl', 'request' => 'Things/ExportThing',
                'params' => [$param('id', 'string'), $param('format', '?string', true, 'html')], 'typedParams' => [$param('id', 'string'), $param('format', '?string', true, 'html')],
                'arguments' => [$variable('id'), $variable('format')],
                'returns' => 'projection', 'projection' => ['type' => 'string', 'path' => 'data.url', 'required' => []], 'refusals' => [],
            ],
            $methods['exportThing'],
            'a projection of the JSON body, with the default each method gives the argument',
        );
        $this->assertSame(['type' => 'array', 'path' => 'data', 'required' => ['id']], $methods['importThing']['projection'], 'a projection with a member it requires');
    }

    public function test_a_class_that_only_extends_a_request_is_an_alias_of_it(): void
    {
        [$model, $options] = ThingsKit::kit();
        $files = M::generate($model, $options + ['aliases' => ['Requests/Things/FetchThing.php' => 'Requests/Things/GetThing.php']]);
        $php = PhpClientReader::read($files);

        $this->assertSame(['Things/FetchThing' => 'Things/GetThing'], $php->aliases);
        $this->assertArrayNotHasKey('Things/FetchThing', $php->requests);
        $this->assertCount(10, $php->requests, 'request classes of the kit');
    }

    public function test_an_alias_of_something_that_is_not_a_request_is_refused(): void
    {
        $files = self::client();
        $files['Requests/Things/FetchThing.php'] = "<?php\n\nnamespace Splicewire\\Client\\Requests\\Things;\n\nclass FetchThing extends Missing\n{\n}\n";

        try {
            PhpClientReader::read($files);
            $this->fail('The alias was read.');
        } catch (UnreadablePhpClient $unreadable) {
            $this->assertSame('Requests/Things/FetchThing.php', $unreadable->source);
            $this->assertSame('[Requests/Things/FetchThing.php] It extends [Things/Missing], which is not a request class of the client.', $unreadable->getMessage());
        }
    }

    #[DataProvider('unreadable')]
    public function test_php_the_generator_does_not_write_is_refused(string $file, string $from, string $to, string $detail): void
    {
        $files = self::client();
        $this->assertSame(1, substr_count($files[$file], $from), 'The generated client holds the text this case changes, once.');
        $files[$file] = str_replace($from, $to, $files[$file]);

        try {
            PhpClientReader::read($files);
            $this->fail('The client was read.');
        } catch (UnreadablePhpClient $unreadable) {
            $this->assertSame($file, $unreadable->source);
            $this->assertSame("[{$file}] {$detail}", $unreadable->getMessage());
        }
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function unreadable(): array
    {
        $get = 'Requests/Things/GetThing.php';
        $list = 'Requests/Things/ListThing.php';
        $create = 'Requests/Things/CreateThing.php';
        $upload = 'Requests/Uploads/CreateUpload.php';
        $things = 'Resource/Things.php';

        $filtered = '        return array_filter($query, fn ($value) => $value !== null);';
        $unfiltered = 'defaultQuery() does not return $query without its null values.';
        $listing = "        \$query = [\n            'q' => \$this->q,";
        $family = '$query["filter[{$facet}]"] = $value;';
        $loop = "        foreach (\$this->filter as \$facet => \$value) {\n            {$family}\n        }\n";
        $asItIs = 'The query family [filter[facet]] does not send the value of each facet as it is.';
        $tags = "new MultipartValue(name: 'tags', value: \$value)";
        $element = 'The list part [tags] does not send each element as it is.';
        $title = "[new MultipartValue(name: 'title', value: \$this->title)]";
        $leftOut = 'The part [title] is not left out exactly when its property is null.';
        $flag = "\$this->public ? '1' : '0'";
        $forwards = fn (string $method, string $to): string => "The method [{$method}] does not pass its own parameters on to [{$to}], each once and in order.";
        $update = "public function update(string \$id, ?string \$name = null): Thing\n    {\n        return Thing::fromResponse(\$this->updateThing(\$id, \$name));";

        return [
            'a verb that is not a Method constant' => [$get, 'Method::GET;', "Method::from('GET');", 'Its $method is not a Method constant.'],
            'an endpoint built by a call' => [$get, 'return "/things/{$this->thingId}";', "return implode('/', ['', 'things', \$this->thingId]);", 'resolveEndpoint() returns something other than a string.'],
            'an endpoint that interpolates something other than a property' => [$get, 'return "/things/{$this->thingId}";', 'return "/things/{$id}";', 'An endpoint segment is not a property of the request.'],
            'a parameter with a union type' => [$get, 'protected string $thingId,', 'protected string|int $thingId,', 'A parameter has no simple type.'],
            'a default that is not a constant' => [$list, 'protected ?int $page = 1,', 'protected ?int $page = PHP_INT_MAX,', 'A default or a fixed argument is not a constant: Expression of type Expr_ConstFetch cannot be evaluated'],
            'a body built in two statements' => [$create, "        return [\n            'name' => \$this->name,", "        \$body = [];\n\n        return [\n            'name' => \$this->name,", 'defaultBody() is not a single return.'],
            'a body with no body trait' => [$create, "    use HasJsonBody;\n", '', 'It has a defaultBody() and no body trait.'],
            'a JSON member that is not a property' => [$create, "'note' => \$this->note,", "'note' => trim(\$this->note),", 'The body member [note] is not a property of the request.'],
            'a JSON member under a computed key' => [$create, "'note' => \$this->note,", '$this->name => $this->note,', 'A member of a JSON body is not a string key with a property.'],
            'a multipart body that is not a list of parts' => [$upload, "        return [\n            new MultipartValue(name: 'file'", "        return \$this->parts ?? [\n            new MultipartValue(name: 'file'", 'defaultBody() of a multipart request returns something other than a list of parts.'],
            'a second part that is always sent' => [
                $upload,
                "...(\$this->title === null ? [] : [new MultipartValue(name: 'title', value: \$this->title)]),",
                "new MultipartValue(name: 'title', value: \$this->title),",
                'The part [title] is always sent and is not the file.',
            ],
            'a list part that sends something else for each element' => [
                $upload,
                "...array_map(fn (\$value) => new MultipartValue(name: 'tags', value: \$value), \$this->tags),",
                "...array_map(fn (\$value) => self::part('tags', \$value), \$this->tags),",
                'A list part is not one MultipartValue for each element.',
            ],
            'a list part over something other than a property' => [
                $upload,
                "new MultipartValue(name: 'tags', value: \$value), \$this->tags)",
                "new MultipartValue(name: 'tags', value: \$value), array_unique(\$this->tags))",
                'The part [tags] is not a property of the request.',
            ],
            'a part that tests one property and sends another' => [
                $upload,
                "[new MultipartValue(name: 'title', value: \$this->title)]",
                "[new MultipartValue(name: 'title', value: \$this->fileName)]",
                'The part [title] tests one property and sends another.',
            ],
            'a part in a form the generator does not write' => [
                $upload,
                "...(\$this->title === null ? [] : [new MultipartValue(name: 'title', value: \$this->title)]),",
                '...$this->extra(),',
                'A multipart part is in none of the three forms the generator writes.',
            ],
            'a part with a computed name' => [
                $upload,
                "new MultipartValue(name: 'file', value: \$this->file, filename: \$this->fileName)",
                'new MultipartValue(name: $this->fileName, value: $this->file, filename: $this->fileName)',
                'A MultipartValue is not built from a literal name and a value.',
            ],
            'a part built by position' => [
                $upload,
                "new MultipartValue(name: 'file', value: \$this->file, filename: \$this->fileName)",
                "new MultipartValue('file', \$this->file, \$this->fileName)",
                'A MultipartValue is not built from a literal name and a value.',
            ],
            'a part built with another class' => [$upload, 'use Saloon\Data\MultipartValue;', 'use Acme\Data\MultipartValue;', 'A part is built with something other than a Saloon MultipartValue.'],
            'the file under something other than the file name' => [$upload, 'filename: $this->fileName)', 'filename: $this->title)', 'The part [file] is always sent and is not the file.'],
            'a list part that sends a fixed value' => [$upload, $tags, "new MultipartValue(name: 'tags', value: 'fixed')", $element],
            'a list part whose callback does not forward its element' => [$upload, "fn (\$value) => new MultipartValue(name: 'tags'", "fn (\$item) => new MultipartValue(name: 'tags'", $element],
            'a list part with a file name' => [$upload, $tags, "new MultipartValue(name: 'tags', value: \$value, filename: 'x')", $element],
            'a list part mapped over two arrays' => [$upload, '$value), $this->tags)', '$value), $this->tags, array_keys($this->tags))', 'A list part is not one MultipartValue for each element.'],
            'a scalar part left out under another test' => [$upload, '$this->title === null ? []', "\$this->title === '' ? []", $leftOut],
            'a scalar part left out when it is not null' => [$upload, '$this->title === null ? []', '$this->title !== null ? []', $leftOut],
            'a scalar part that sends something when it is null' => [$upload, '$this->title === null ? [] :', "\$this->title === null ? [new MultipartValue(name: 'title', value: '')] :", $leftOut],
            'a scalar part that sends a fixed value' => [$upload, $title, "[new MultipartValue(name: 'title', value: 'fixed')]", 'The part [title] is not a property of the request.'],
            'a scalar part with a file name' => [$upload, $title, "[new MultipartValue(name: 'title', value: \$this->title, filename: 'x')]", 'The part [title] carries a file name and is not the file.'],
            'a scalar part that sends two parts' => [
                $upload,
                $title,
                "[new MultipartValue(name: 'title', value: \$this->title), new MultipartValue(name: 'title', value: \$this->title)]",
                'A multipart part is in none of the three forms the generator writes.',
            ],
            'a boolean part sent as other strings' => [$upload, $flag, "\$this->public ? 'true' : 'false'", "The part [public] does not send a boolean as '1' or '0'."],
            'a boolean part with its branches the other way round' => [$upload, $flag, "\$this->public ? '0' : '1'", "The part [public] does not send a boolean as '1' or '0'."],
            'a boolean part that tests another property' => [$upload, $flag, "\$this->title ? '1' : '0'", 'The part [public] tests one property and sends another.'],
            'a query parameter that is not a property' => [$list, "'q' => \$this->q,", "'q' => trim((string) \$this->q),", 'The query parameter [q] is not a property of the request.'],
            'a query parameter under a computed key' => [$list, "'q' => \$this->q,", '$this->q => $this->q,', 'A query parameter is not a string key with a property.'],
            'a query family under another form of key' => [$list, '$query["filter[{$facet}]"] = $value;', '$query["filter.{$facet}"] = $value;', 'A query family is not written as prefix[facet].'],
            'a query built with a statement the generator does not write' => [
                $list,
                '        return array_filter($query, fn ($value) => $value !== null);',
                "        unset(\$query['q']);\n\n        return array_filter(\$query, fn (\$value) => \$value !== null);",
                'defaultQuery() holds a statement the generator does not write.',
            ],
            'a query that returns something else' => [$list, $filtered, '        return [];', $unfiltered],
            'a query returned with its null values' => [$list, $filtered, '        return $query;', $unfiltered],
            'a query filtered by another test' => [$list, 'fn ($value) => $value !== null);', "fn (\$value) => \$value !== '');", $unfiltered],
            'a query that filters another array' => [$list, 'array_filter($query,', 'array_filter($this->filter,', $unfiltered],
            'a query filtered by its keys' => [$list, '$value !== null);', '$value !== null, ARRAY_FILTER_USE_KEY);', $unfiltered],
            'a query that does not begin with its parameters' => [$list, $listing, "        \$query = \$this->base + [\n            'q' => \$this->q,", 'defaultQuery() does not begin by listing its parameters in $query.'],
            'a query listed in another variable' => [$list, $listing, "        \$params = [\n            'q' => \$this->q,", 'defaultQuery() does not begin by listing its parameters in $query.'],
            'a query parameter listed twice' => [$list, "'q' => \$this->q,", "'q' => \$this->q,\n            'q' => \$this->page,", 'The query parameter [q] is listed twice.'],
            'a query family that sends a fixed value' => [$list, $family, '$query["filter[{$facet}]"] = \'fixed\';', $asItIs],
            'a query family that takes its values by reference' => [$list, 'as $facet => $value)', 'as $facet => &$value)', $asItIs],
            'a query family with a suffix after the facet' => [$list, $family, '$query["filter[{$facet}]x"] = $value;', 'A query family is not written as prefix[facet].'],
            'a query family keyed by its value' => [$list, $family, '$query["filter[{$value}]"] = $value;', 'A query family is not written as prefix[facet].'],
            'a query family loop with a second statement' => [$list, $family, $family."\n            \$query['q'] = null;", 'A query family is not written as prefix[facet].'],
            'a query family written into another array' => [$list, $family, '$other["filter[{$facet}]"] = $value;', 'The query family [filter[facet]] is not written into $query.'],
            'a query family written twice' => [$list, $loop, $loop.$loop, 'The query family [filter] is written twice.'],
            'a method that sends a request it does not name' => [$things, 'return $this->connector->send(new DeleteThing($id));', 'return $this->connector->send(new $request($id));', 'The method [deleteThing] sends a request whose class is not named.'],
            'a method that sends a class the client does not have' => [$things, 'return $this->connector->send(new DeleteThing($id));', 'return $this->connector->send(new RemoveThing($id));', 'The method [deleteThing] sends [Resource/RemoveThing], which is not a request class of the client.'],
            'a method that does not send' => [$things, 'return $this->connector->send(new DeleteThing($id));', 'return $this->connector->pending($id);', 'The method [deleteThing] neither sends a request nor calls a method that does.'],
            'a fixed argument that is not a constant' => [$things, 'new PublishThing($thing, $mode, true)', 'new PublishThing($thing, $mode, time() > 0)', 'A default or a fixed argument is not a constant: Expression of type Expr_FuncCall cannot be evaluated'],
            'a typed method that returns something else' => [
                $things,
                'return Thing::fromResponse($this->getThing($thingId));',
                'return new Thing($this->getThing($thingId)->json());',
                'The typed method [get] returns neither an adapter nor a projection of the JSON body.',
            ],
            'a typed method that does not end by returning' => [
                $things,
                'return Thing::fromResponse($this->getThing($thingId));',
                '$this->getThing($thingId)->throw();',
                'The typed method [get] does not end by returning a value.',
            ],
            'a projection of a path that is not a literal' => [
                $things,
                "\$data = \$this->exportThing(\$id, \$format)->throw()->json('data.url');",
                '$data = $this->exportThing($id, $format)->throw()->json($this->path);',
                'The typed method [exportUrl] projects a path that is not a literal.',
            ],
            'a parameter taken by reference' => [$things, 'public function deleteThing(string $id): Response', 'public function deleteThing(string &$id): Response', 'The parameter [id] is taken by reference or gathers the rest.'],
            'a raw method that passes a constant for a parameter it takes' => [$things, 'new DeleteThing($id)', "new DeleteThing('fixed')", 'The method [deleteThing] takes [$id] and does not pass it on.'],
            'a raw method that passes a variable it was not given' => [$things, 'new UpdateThing($id, $name)', 'new UpdateThing($id, $other)', 'The method [updateThing] passes [$other], which is not a parameter of it.'],
            'a raw method that passes too few arguments' => [$things, 'new ExportThing($id, $format)', 'new ExportThing($id)', 'The method [exportThing] does not pass the constructor one argument for each of its 2 parameters, by position.'],
            'a raw method that passes by name' => [
                $things, 'new ExportThing($id, $format)', 'new ExportThing(format: $format, id: $id)',
                'The method [exportThing] does not pass the constructor one argument for each of its 2 parameters, by position.',
            ],
            'a payload member with a default that is not a constant' => [$things, "\$payload['note'] ?? NULL", "\$payload['note'] ?? time()", 'A default or a fixed argument is not a constant: Expression of type Expr_FuncCall cannot be evaluated'],
            'a typed method that forwards a constant' => [$things, '$this->exportThing($id, $format)->throw()', "\$this->exportThing(\$id, 'pdf')->throw()", $forwards('exportUrl', 'exportThing')],
            'a typed method that forwards in another order' => [$things, '$this->publishThing($thing, $mode)', '$this->publishThing($mode, $thing)', $forwards('publish', 'publishThing')],
            'a typed method that forwards by name' => [$things, '$this->publishThing($thing, $mode)', '$this->publishThing(thing: $thing, mode: $mode)', $forwards('publish', 'publishThing')],
            'a typed method that leaves a parameter out' => [$things, 'Thing::fromResponse($this->updateThing($id, $name))', 'Thing::fromResponse($this->updateThing($id))', $forwards('update', 'updateThing')],
            'a typed method that takes fewer parameters than its raw method' => [
                $things,
                $update,
                "public function update(string \$id): Thing\n    {\n        return Thing::fromResponse(\$this->updateThing(\$id));",
                'The method [update] passes [updateThing] 1 of its 2 parameters.',
            ],
            'a typed method that calls two methods of the resource' => [
                $things,
                'return Thing::fromResponse($this->getThing($thingId));',
                'return Thing::fromResponse($this->getThing($this->normalize($thingId)));',
                'The method [get] calls more than one method of the resource.',
            ],
            'a second typed method of one raw method' => [$things, 'return $this->get($thingId);', 'return Thing::fromResponse($this->getThing($thingId));', 'The method [find] calls [getThing], which already has its typed method.'],
            'another name that forwards a constant' => [$things, 'return $this->get($thingId);', "return \$this->get('fixed');", $forwards('find', 'get')],
            'another name that does something more' => [$things, 'return $this->get($thingId);', "\$thing = \$this->get(\$thingId);\n\n        return \$thing;", 'The method [find] does not return what [get] returns and nothing else.'],
            'another name with a default of its own' => [
                $things, 'public function find(string $thingId): Thing', "public function find(string \$thingId = 'x'): Thing",
                'The method [find] does not take the parameters of [get], of which it is another name.',
            ],
        ];
    }

    public function test_a_file_with_no_class_is_refused(): void
    {
        $files = self::client();
        $files['Requests/Things/GetThing.php'] = "<?php\n\nnamespace Splicewire\\Client\\Requests\\Things;\n\nfunction getThing(): void\n{\n}\n";

        $this->expectException(UnreadablePhpClient::class);
        $this->expectExceptionMessage('[Requests/Things/GetThing.php] It declares no class.');
        PhpClientReader::read($files);
    }

    /**
     * The reader says which property a request sends; it does not say whether that is the right one. A request
     * that sends another property, or one its constructor never set, is read, and the comparison names it.
     *
     * @param  list<string>  $differences
     */
    #[DataProvider('wrongProperties')]
    public function test_a_request_that_sends_the_wrong_property_is_read_and_then_named(string $file, string $from, string $to, array $differences): void
    {
        [$model, $options] = ThingsKit::kit();
        $files = self::client();
        $this->assertSame(1, substr_count($files[$file], $from), 'The generated client holds the text this case changes, once.');
        $files[$file] = str_replace($from, $to, $files[$file]);

        $this->assertSame($differences, SurfaceParity::differences(SurfaceResolver::resolve($model, $options), PhpClientReader::read($files)));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: list<string>}>
     */
    public static function wrongProperties(): array
    {
        $members = fn (string $note): string => "[name from name, note from {$note}, tags from tags, weight from weight]";
        $parts = fn (string $file, string $tags): string => "[file from {$file} as file, title from title as scalar, tags from {$tags} as list, public from public as scalar (boolean)]";
        $query = fn (string $q): string => '{"q":"'.$q.'","page":"page","perPage":"perPage","archived":"archived"}';

        return [
            'a JSON member from a property the constructor never set' => [
                'Requests/Things/CreateThing.php', "'note' => \$this->note,", "'note' => \$this->notes,",
                ["[Things/CreateThing (POST /things)] The body members are {$members('note')} in the surface and {$members('notes')} in PHP."],
            ],
            'a JSON member from another argument' => [
                'Requests/Things/CreateThing.php', "'note' => \$this->note,", "'note' => \$this->name,",
                ["[Things/CreateThing (POST /things)] The body members are {$members('note')} in the surface and {$members('name')} in PHP."],
            ],
            'a query parameter from another argument' => [
                'Requests/Things/ListThing.php', "'q' => \$this->q,", "'q' => \$this->page,",
                ["[Things/ListThing (GET /things)] The query parameters are {$query('q')} in the surface and {$query('page')} in PHP."],
            ],
            'a query family from a property the constructor never set' => [
                'Requests/Things/ListThing.php', 'foreach ($this->filter as', 'foreach ($this->filters as',
                ['[Things/ListThing (GET /things)] The query families are {"filter":"filter"} in the surface and {"filter":"filters"} in PHP.'],
            ],
            'a placeholder from a property the constructor never set' => [
                'Requests/Things/GetThing.php', '{$this->thingId}', '{$this->other}',
                ['[Things/GetThing (GET /things/{id})] The path, with each placeholder named by the PHP property that fills it, is [/things/{thingId}] in the surface and [/things/{other}] in PHP.'],
            ],
            'a whole body from a property the constructor never set' => [
                'Requests/Things/ImportThing.php', 'return $this->payload;', 'return $this->body;',
                ['[Things/ImportThing (POST /things/{id}/import)] The whole body is the argument [payload] in the surface and the property [body] in PHP.'],
            ],
            'a list part from a property the constructor never set' => [
                'Requests/Uploads/CreateUpload.php', '$value), $this->tags)', '$value), $this->labels)',
                ["[Uploads/CreateUpload (POST /uploads)] The body members are {$parts('file', 'tags')} in the surface and {$parts('file', 'labels')} in PHP."],
            ],
            'the file from a property the constructor never set' => [
                'Requests/Uploads/CreateUpload.php', 'value: $this->file,', 'value: $this->stream,',
                ["[Uploads/CreateUpload (POST /uploads)] The body members are {$parts('file', 'tags')} in the surface and {$parts('stream', 'tags')} in PHP."],
            ],
        ];
    }

    /**
     * A method takes an argument and passes it on, and that much the reader checks. What the method calls it, whether
     * it may be left out, what it is when left out and how it is typed are facts the reader hands over, for the raw
     * method and the typed method each: the typed method is the one a caller has, and a default of its own is the
     * value the request is sent with. Each case changes one method and leaves the constructor as the generator wrote
     * it.
     *
     * @param  list<string>  $differences
     */
    #[DataProvider('ownParameters')]
    public function test_a_method_that_takes_an_argument_its_own_way_is_read_and_then_named(string $from, string $to, array $differences): void
    {
        [$model, $options] = ThingsKit::kit();
        $files = self::client();
        $this->assertSame(1, substr_count($files['Resource/Things.php'], $from), 'The generated client holds the text this case changes, once.');
        $files['Resource/Things.php'] = str_replace($from, $to, $files['Resource/Things.php']);

        $this->assertSame($differences, SurfaceParity::differences(SurfaceResolver::resolve($model, $options), PhpClientReader::read($files)));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: list<string>}>
     */
    public static function ownParameters(): array
    {
        $export = '[Things::exportUrl (GET /things/{id}/export)]';
        $update = '[Things::update (POST /things/{id})]';
        $replace = '[Things::replace (PUT /things/{id}/note)]';
        $typed = "public function exportUrl(string \$id, ?string \$format = 'html'): string";
        $signature = 'public function update(string $id, ?string $name = null): Thing';

        return [
            'the value when unset, in the typed method alone' => [
                $typed, "public function exportUrl(string \$id, ?string \$format = 'pdf'): string",
                ["{$export} The argument [format] is \"html\" when unset in the surface and \"pdf\" in the PHP method [exportUrl]."],
            ],
            'the value when unset, in the raw method alone' => [
                "public function exportThing(string \$id, ?string \$format = 'html'): Response", "public function exportThing(string \$id, ?string \$format = 'pdf'): Response",
                ["{$export} The argument [format] is \"html\" when unset in the surface and \"pdf\" in the PHP method [exportThing]."],
            ],
            'optional made required, in the typed method alone' => [
                $typed, 'public function exportUrl(string $id, string $format): string',
                ["{$export} The argument [format] is optional in the surface and required in the PHP method [exportUrl]."],
            ],
            'required made optional, in the typed method alone' => [
                $signature, "public function update(string \$id = 'x', ?string \$name = null): Thing",
                ["{$update} The argument [id] is required in the surface and optional in the PHP method [update]."],
            ],
            'the type, in the typed method alone' => [
                $signature, 'public function update(int $id, ?string $name = null): Thing',
                ["{$update} The argument [id] is string in the surface, which PHP would type as string; the PHP method [update] types it as int."],
            ],
            'the name, in the typed method alone' => [
                "{$signature}\n    {\n        return Thing::fromResponse(\$this->updateThing(\$id, \$name));",
                "public function update(string \$id, ?string \$label = null): Thing\n    {\n        return Thing::fromResponse(\$this->updateThing(\$id, \$label));",
                ["{$update} The surface names the argument [name] and the PHP method [update] takes it as [label]."],
            ],
            'the order a raw method passes its parameters in' => [
                'new UpdateThing($id, $name)', 'new UpdateThing($name, $id)',
                [
                    '[Things/UpdateThing (POST /things/{id})] The argument 0 is [id] in the surface and [name] in PHP.',
                    '[Things/UpdateThing (POST /things/{id})] The argument 1 is [name] in the surface and [id] in PHP.',
                    "{$update} The surface names the argument [id] and this PHP method takes it as [name].",
                    "{$update} The argument [id] is required in the surface and optional in the PHP method [updateThing].",
                    "{$update} The argument [id] is required in the surface and optional in the PHP method [update].",
                    "{$update} The surface names the argument [name] and this PHP method takes it as [id].",
                    "{$update} The argument [name] is optional in the surface and required in the PHP method [updateThing].",
                    "{$update} The argument [name] is optional in the surface and required in the PHP method [update].",
                ],
            ],
            'a payload member that may no longer be left out' => [
                "\$payload['note'] ?? NULL", "\$payload['note']",
                ["{$replace} The argument [note] is optional in the surface and the payload member [note] may not be left out in PHP."],
            ],
            'a required payload member that may be left out' => [
                "\$payload['name'],", "\$payload['name'] ?? 'x',",
                ["{$replace} The argument [name] is required in the surface and the payload member [name] may be left out in PHP."],
            ],
            'what is sent when a payload member is left out' => [
                "\$payload['note'] ?? NULL", "\$payload['note'] ?? 'none'",
                ["{$replace} The argument [note] is null when unset in the surface and PHP sends \"none\" when the payload member [note] is left out."],
            ],
        ];
    }

    public function test_a_file_that_does_not_parse_is_refused_with_the_parser_s_reason(): void
    {
        $files = self::client();
        $files['Requests/Things/GetThing.php'] = str_replace('protected string $thingId,', 'protected string $thingId', $files['Requests/Things/GetThing.php']).'}';

        $this->expectException(UnreadablePhpClient::class);
        $this->expectExceptionMessage('[Requests/Things/GetThing.php] It does not parse: ');
        PhpClientReader::read($files);
    }

    /**
     * @return array<string, string>
     */
    private static function client(): array
    {
        return M::generate(...ThingsKit::kit());
    }
}
