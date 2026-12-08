<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Splicewire\Beam\Codegen\Polyglot\Parity\PhpClient;
use Splicewire\Beam\Codegen\Polyglot\Parity\PhpClientReader;
use Splicewire\Beam\Codegen\Polyglot\Parity\SurfaceParity;
use Splicewire\Beam\Codegen\Polyglot\Parity\UnreadablePhpClient;
use Splicewire\Beam\Codegen\Polyglot\Surface\Surface;
use Splicewire\Beam\Codegen\Polyglot\SurfaceResolver;

/**
 * The surface resolved for the flagship fixture is the PHP client the host generated from the same model and
 * options: no difference, over every registered operation.
 *
 * An empty list proves that only if the comparison can come back non-empty, so the same test is run with one thing
 * changed in the frozen PHP source at a time, and each change must come back as the one difference it is. The
 * changes are made in memory; the fixture is never written.
 *
 * A change that leaves PHP the reader has no fact for (a query that is not returned, a part that sends a constant,
 * a typed method that forwards something other than what it was given) stops the reader, naming the file.
 */
class SurfaceParityFixtureTest extends TestCase
{
    private static ?Surface $surface = null;

    public function test_the_surface_is_the_php_client(): void
    {
        $this->assertSame([], SurfaceParity::differences(self::surface(), PhpClientReader::read(FlagshipSdkFixture::phpClient())));
    }

    /**
     * What the reader found in the frozen client, so that "no difference" is known to be over all of it. Units:
     * request classes, alias classes, resource classes, raw methods, typed methods.
     */
    public function test_the_reader_read_the_whole_php_client(): void
    {
        $php = PhpClientReader::read(FlagshipSdkFixture::phpClient());
        $files = array_keys(FlagshipSdkFixture::phpClient());
        $methods = array_merge(...array_values($php->methods));

        $this->assertCount(count(preg_grep('#^Requests/#', $files) ?: []), [...$php->requests, ...$php->aliases], 'every file under Requests/ is a request class or an alias of one');
        $this->assertCount(count(preg_grep('#^Resource/#', $files) ?: []), $php->methods, 'every file under Resource/ is a resource class');
        $this->assertSame(
            ['requests' => 96, 'aliases' => 6, 'resources' => 24, 'methods' => 101, 'typed' => 65],
            [
                'requests' => count($php->requests),
                'aliases' => count($php->aliases),
                'resources' => count($php->methods),
                'methods' => count($methods),
                'typed' => count(array_filter($methods, fn (array $method): bool => $method['typed'] !== null)),
            ],
        );

        $returns = array_count_values(array_column($methods, 'returns'));
        ksort($returns);
        $this->assertSame(['list' => 1, 'none' => 36, 'one' => 33, 'projection' => 31], $returns, 'methods, by how PHP reads the response');

        $bodies = array_count_values(array_column($php->requests, 'body'));
        ksort($bodies);
        $this->assertSame(['collapsed' => 7, 'json' => 33, 'multipart' => 2, 'none' => 54], $bodies, 'request classes, by body');
        $this->assertSame(70, array_sum(array_map(fn (array $request): int => count($request['query']), $php->requests)), 'query parameters');
        $this->assertSame(9, array_sum(array_map(fn (array $request): int => count($request['families']), $php->requests)), 'query families');
        $this->assertCount(2, array_filter($methods, fn (array $method): bool => $method['refusals'] !== []), 'methods that dispatch a declared refusal');
    }

    /**
     * @param  list<string>  $differences
     */
    #[DataProvider('changes')]
    public function test_one_change_to_the_php_client_is_one_named_difference(string $file, string $from, string $to, array $differences): void
    {
        $files = FlagshipSdkFixture::phpClient();
        $this->assertStringContainsString($from, $files[$file], 'The fixture no longer holds the text this case changes.');
        $files[$file] = str_replace($from, $to, $files[$file]);

        $this->assertSame($differences, SurfaceParity::differences(self::surface(), PhpClientReader::read($files)));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: list<string>}>
     */
    public static function changes(): array
    {
        $export = 'Requests/Compositions/ExportComposition.php';
        $exportAt = '[Compositions/ExportComposition (GET /splice/tower/compositions/{id}/export)]';
        $analyze = 'Requests/Media/AnalyzeMedium.php';
        $analyzeAt = '[Media/AnalyzeMedium (POST /beam/media/{id}/analyze)]';
        $refusal = fn (string $php): array => [
            '[Compositions::augment (POST /splice/tower/compositions/{id}/augment)] The refusals, by status with the members that mark one, are {"422":["code","detail","stage","attempts","refusal_reason","members"]} in the surface and '.$php.' in PHP.',
            '[Compositions::augmentation (GET /splice/tower/compositions/{id}/augmentation)] The refusals, by status with the members that mark one, are {"422":["code","detail","stage","attempts","refusal_reason","members"]} in the surface and '.$php.' in PHP.',
        ];

        return [
            'the verb' => [$export, 'Method::GET;', 'Method::POST;', ["{$exportAt} The verb is GET in the surface and POST in PHP."]],
            'the value when unset' => [$export, "\$format = 'html'", "\$format = 'pdf'", ["{$exportAt} The argument 1 [format] is \"html\" when unset in the surface and \"pdf\" in PHP."]],
            'optional made required' => [$export, "protected ?string \$format = 'html',", 'protected string $format,', ["{$exportAt} The argument 1 [format] is optional in the surface and required in PHP."]],
            'the type of an argument' => [$export, 'protected ?string $format', 'protected ?int $format', ["{$exportAt} The argument 1 [format] is string in the surface, which PHP would type as string; the PHP constructor types it as ?int."]],
            'the path' => [$export, '/export"', '/exports"', ["{$exportAt} The path, with each placeholder named by the PHP property that fills it, is [/splice/tower/compositions/{id}/export] in the surface and [/splice/tower/compositions/{id}/exports] in PHP."]],
            'the argument that fills a placeholder' => [$export, '{$this->id}/export', '{$this->format}/export', ["{$exportAt} The path, with each placeholder named by the PHP property that fills it, is [/splice/tower/compositions/{id}/export] in the surface and [/splice/tower/compositions/{format}/export] in PHP."]],
            'a query parameter name' => [$export, "'format' => \$this->format,", "'fmt' => \$this->format,", ["{$exportAt} The query parameters are {\"format\":\"format\"} in the surface and {\"fmt\":\"format\"} in PHP."]],
            'a JSON member name' => [$analyze, "'binding' => \$this->binding,", "'bind' => \$this->binding,", ["{$analyzeAt} The body members are [measurement from measurement, params from params, binding from binding] in the surface and [measurement from measurement, params from params, bind from binding] in PHP."]],
            'the order of JSON members' => [
                $analyze,
                "            'params' => \$this->params,\n            'binding' => \$this->binding,",
                "            'binding' => \$this->binding,\n            'params' => \$this->params,",
                ["{$analyzeAt} The body members are [measurement from measurement, params from params, binding from binding] in the surface and [measurement from measurement, binding from binding, params from params] in PHP."],
            ],
            'a multipart part name' => [
                'Requests/Fragments/CreateAttach.php', "name: 'tags'", "name: 'tag'",
                ['[Fragments/CreateAttach (POST /splice/tower/fragments/attach)] The body members are [file from file as file, tags from tags as list] in the surface and [file from file as file, tag from tags as list] in PHP.'],
            ],
            'a collapsed body written member by member' => [
                'Requests/Auth/CreateLogin.php', 'return $this->credentials;', "return ['credentials' => \$this->credentials];",
                ['[Auth/CreateLogin (POST /api/v1/login)] The body is collapsed in the surface and json in PHP.'],
            ],
            'a query family prefix' => [
                'Requests/Thread/ListThread.php', '$query["filter[{$facet}]"]', '$query["where[{$facet}]"]',
                ['[Thread/ListThread (GET /splice/tower/threads)] The query families are {"filter":"filter"} in the surface and {"where":"filter"} in PHP.'],
            ],
            'a parameter the surface lists as left out, sent' => [
                'Requests/Tags/ListTag.php', "'perPage' => \$this->perPage,", "'perPage' => \$this->perPage,\n            'per_page' => \$this->perPage,",
                [
                    '[Tags/ListTag (GET /beam/taxonomy/tags)] The query parameters are {"sort":"sort","page":"page","perPage":"perPage","filterVariant":"filterVariant","cursor":"cursor"} in the surface and {"sort":"sort","page":"page","perPage":"perPage","per_page":"perPage","filterVariant":"filterVariant","cursor":"cursor"} in PHP.',
                    '[Tags/ListTag (GET /beam/taxonomy/tags)] The surface lists [per_page] as a parameter PHP does not send, and PHP sends it.',
                ],
            ],
            'the path a projection reads' => [
                'Resource/Schemas.php', "->json('data.\$id')", "->json('data.id')",
                ['[Schemas::store (POST /beam/schemas)] The projection is {"type":"string","path":"data.$id","required":[]} in the surface and {"type":"string","path":"data.id","required":[]} in PHP.'],
            ],
            'a method name' => [
                'Resource/Schemas.php', 'public function latest(string $stem)', 'public function newest(string $stem)',
                ['[Schemas::latest (GET /beam/schemas/{stem}/latest)] The method is named [latest] in the surface and [newest] in PHP.'],
            ],
            'one object read as a list' => [
                'Resource/Schemas.php', 'SchemaDescriptor::fromResponse($this->latestResponse($stem))', 'array_map(fn ($row) => SchemaDescriptor::fromArray($row), $this->latestResponse($stem)->json())',
                ['[Schemas::latest (GET /beam/schemas/{stem}/latest)] The surface returns record and PHP reads a list.'],
            ],
            'the value a method fixes' => [
                'Resource/Media.php', 'new SynthesizeMedium($id, true)', 'new SynthesizeMedium($id, false)',
                ['[Media::synthesize (POST /beam/media/{id}/synthesize)] The method fixes {"async":true} in the surface and {"async":false} in PHP.'],
            ],
            'a member that marks a refusal' => [
                'Resource/Compositions.php', "array_key_exists('stage', \$body)", "array_key_exists('phase', \$body)",
                $refusal('{"422":["code","detail","phase","attempts","refusal_reason","members"]}'),
            ],
            'the status of a refusal' => [
                'Resource/Compositions.php', '$response->status() === 422', '$response->status() === 409',
                $refusal('{"409":["code","detail","stage","attempts","refusal_reason","members"]}'),
            ],
            'the value when unset, in the typed method alone' => [
                'Resource/Compositions.php', "public function export(string \$id, ?string \$format = 'html'): ExportResult", "public function export(string \$id, ?string \$format = 'pdf'): ExportResult",
                ['[Compositions::export (GET /splice/tower/compositions/{id}/export)] The argument [format] is "html" when unset in the surface and "pdf" in the PHP method [export].'],
            ],
            'the value when unset, in the raw method alone' => [
                'Resource/Compositions.php', "public function exportComposition(string \$id, ?string \$format = 'html'): Response", "public function exportComposition(string \$id, ?string \$format = 'pdf'): Response",
                ['[Compositions::export (GET /splice/tower/compositions/{id}/export)] The argument [format] is "html" when unset in the surface and "pdf" in the PHP method [exportComposition].'],
            ],
        ];
    }

    #[DataProvider('stops')]
    public function test_one_change_the_reader_has_no_fact_for_stops_it(string $file, string $from, string $to, string $detail): void
    {
        $files = FlagshipSdkFixture::phpClient();
        $this->assertSame(1, substr_count($files[$file], $from), 'The fixture holds the text this case changes, once.');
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
    public static function stops(): array
    {
        $tags = 'Requests/Tags/ListTag.php';
        $family = '$query["filter[{$facet}]"] = $value;';

        return [
            'a query that is built and not returned' => [$tags, 'return array_filter($query, fn ($value) => $value !== null);', 'return [];', 'defaultQuery() does not return $query without its null values.'],
            'a query family that sends a fixed value' => [$tags, $family, '$query["filter[{$facet}]"] = \'fixed\';', 'The query family [filter[facet]] does not send the value of each facet as it is.'],
            'a query family with a suffix after the facet' => [$tags, $family, '$query["filter[{$facet}]x"] = $value;', 'A query family is not written as prefix[facet].'],
            'a list part that sends a fixed value for each element' => [
                'Requests/Fragments/CreateAttach.php', "name: 'tags', value: \$value", "name: 'tags', value: 'fixed'",
                'The list part [tags] does not send each element as it is.',
            ],
            'a typed method that forwards a constant' => [
                'Resource/Compositions.php', 'ExportResult::fromResponse($this->exportComposition($id, $format))', "ExportResult::fromResponse(\$this->exportComposition(\$id, 'pdf'))",
                'The method [export] does not pass its own parameters on to [exportComposition], each once and in order.',
            ],
        ];
    }

    public function test_a_request_class_the_surface_does_not_have_is_a_difference(): void
    {
        $files = FlagshipSdkFixture::phpClient();
        $files['Requests/Schemas/Extra.php'] = str_replace('class GetSchema', 'class Extra', $files['Requests/Schemas/GetSchema.php']);

        $this->assertSame(
            ['[Schemas] The PHP client has the request class [Extra] and the surface has no request of that name.'],
            SurfaceParity::differences(self::surface(), PhpClientReader::read($files)),
        );
    }

    public function test_a_service_the_php_client_does_not_have_is_a_difference(): void
    {
        $files = array_filter(
            FlagshipSdkFixture::phpClient(),
            fn (string $path): bool => ! str_starts_with($path, 'Requests/Schemas/') && $path !== 'Resource/Schemas.php',
            ARRAY_FILTER_USE_KEY,
        );

        $this->assertSame(
            ['[Schemas] The surface has this service and the PHP client has no resource or request class for it.'],
            SurfaceParity::differences(self::surface(), PhpClientReader::read($files)),
        );
    }

    /**
     * The other direction: the PHP client as frozen, the surface resolved for a registry one operation shorter.
     */
    public function test_an_operation_the_surface_does_not_register_is_a_difference(): void
    {
        $options = FlagshipSdkFixture::options();
        $this->assertSame('GET /beam/schemas/{stem}/versions', array_pop($options['domains']['Schemas']));

        $this->assertSame(
            [
                '[Schemas] The PHP client has the request class [ListVersion] and the surface has no request of that name.',
                '[Schemas] The PHP resource method [versions] sends [Schemas/ListVersion], which is not a request of this service in the surface.',
            ],
            SurfaceParity::differences(SurfaceResolver::resolve(FlagshipSdkFixture::model(), $options), PhpClientReader::read(FlagshipSdkFixture::phpClient())),
        );
    }

    /**
     * A method's own parameter name is the name the surface gives the argument; PHP's constructor keeps the wire's.
     */
    public function test_the_name_a_method_takes_an_argument_by_is_compared(): void
    {
        $files = FlagshipSdkFixture::phpClient();
        $from = "public function synthesisMedium(string \$id, ?string \$runKey = null): Response\n    {\n        return \$this->connector->send(new ListSynthesi(\$id, \$runKey));";
        $this->assertStringContainsString($from, $files['Resource/Media.php']);
        $files['Resource/Media.php'] = str_replace($from, str_replace('$runKey', '$run', $from), $files['Resource/Media.php']);

        $this->assertSame(
            ['[Media/ListSynthesi (GET /beam/media/{id}/synthesis)] The argument 1 is [runKey] in the surface and [run] in PHP.'],
            array_values(array_filter(
                SurfaceParity::differences(self::surface(), PhpClientReader::read($files)),
                fn (string $difference): bool => str_starts_with($difference, '[Media/ListSynthesi '),
            )),
        );
    }

    public function test_the_reader_is_given_php_source_and_nothing_else(): void
    {
        $this->assertInstanceOf(PhpClient::class, PhpClientReader::read([]));
        $this->assertSame([], PhpClientReader::read(['README.md' => 'not PHP', 'SplicewireConnector.php' => '<?php broken('])->requests);
    }

    private static function surface(): Surface
    {
        return self::$surface ??= SurfaceResolver::resolve(FlagshipSdkFixture::model(), FlagshipSdkFixture::options());
    }
}
