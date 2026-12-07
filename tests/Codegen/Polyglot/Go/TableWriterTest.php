<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot\Go;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Splicewire\Beam\Codegen\Polyglot\Go\GoClientGenerator;
use Splicewire\Beam\Codegen\Polyglot\Go\TableWriter;
use Splicewire\Beam\Codegen\Polyglot\Surface\Arg;
use Splicewire\Beam\Codegen\Polyglot\Surface\ArgLocation;
use Splicewire\Beam\Codegen\Polyglot\Surface\Body;
use Splicewire\Beam\Codegen\Polyglot\Surface\BodyKind;
use Splicewire\Beam\Codegen\Polyglot\Surface\EnumType;
use Splicewire\Beam\Codegen\Polyglot\Surface\Method;
use Splicewire\Beam\Codegen\Polyglot\Surface\Request;
use Splicewire\Beam\Codegen\Polyglot\Surface\Returns;
use Splicewire\Beam\Codegen\Polyglot\Surface\ReturnsKind;
use Splicewire\Beam\Codegen\Polyglot\Surface\Service;
use Splicewire\Beam\Codegen\Polyglot\Surface\Surface;
use Splicewire\Beam\Codegen\Polyglot\Surface\SurfaceType;
use Splicewire\Beam\Codegen\Polyglot\Surface\TypeKind;
use Splicewire\Beam\Codegen\Polyglot\SurfaceResolver;
use Splicewire\Beam\Tests\Codegen\Polyglot\FlagshipSdkFixture;
use Splicewire\Beam\Tests\Codegen\Polyglot\ThingsKit;

/**
 * `conformance/table_test.go`: how the generated table calls each method with a case of the wire corpus.
 *
 * The golden test holds the bytes. These say what the bytes have to mean: an entry for each service under its
 * domain, a `case` for each method under the name a case of the corpus calls it by, each argument read by the name a
 * case gives it, and nothing read for an argument a method binds. Whether the table compiles and replays the corpus
 * is the toolchain proof's (`composer polyglot:go-client`).
 */
final class TableWriterTest extends TestCase
{
    public function test_the_table_is_a_generated_file_of_its_own_package_and_the_manifest_lists_it(): void
    {
        $files = GoClientModels::files('things');
        $manifest = json_decode($files['MANIFEST.json'], true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('conformance/table_test.go', TableWriter::PATH);
        $this->assertStringStartsWith(GoClientGenerator::HEADER."\n\npackage conformance\n\n", $files[TableWriter::PATH]);
        $this->assertContains(TableWriter::PATH, $manifest['files']);
    }

    /**
     * The hand-written harness beside the table declares the rest of the package. A second name here could meet one
     * of its names, and a name taken from a surface could be anything.
     */
    #[DataProvider('models')]
    public function test_the_table_declares_one_name(string $model): void
    {
        preg_match_all('/^(?:var|func|type|const) \S+/m', GoClientModels::files($model)[TableWriter::PATH], $declared);

        $this->assertSame(['var table'], $declared[0]);
    }

    #[DataProvider('models')]
    public function test_each_service_has_one_entry_under_the_domain_the_corpus_names_it_by(string $model): void
    {
        $surface = self::surface($model);
        $table = GoClientModels::files($model)[TableWriter::PATH];

        preg_match_all('/^\t"([^"]+)": func\(c \*call\) \{\n\t\tswitch c\.method \{$/m', $table, $entries);

        $this->assertSame(array_map(static fn (Service $service): string => $service->domain, $surface->services), $entries[1]);
        $this->assertSame($entries[1], array_values(array_unique($entries[1])), 'an entry for each service, each once');
        $this->assertSame(count($surface->services), substr_count($table, "\n\t\tdefault:\n\t\t\tc.unknown()\n\t\t}\n\t},\n"), 'each ends by refusing a method it does not have');
        $this->assertSame(count($surface->services), preg_match_all('/^\t\S/m', $table) - count($surface->services), 'no entry that is not a service');
    }

    #[DataProvider('models')]
    public function test_each_method_has_one_case_under_the_name_a_case_calls_it_by(string $model): void
    {
        $table = GoClientModels::files($model)[TableWriter::PATH];
        $entries = preg_split('/^\t"[^"]+": func\(c \*call\) \{$/m', $table);
        array_shift($entries);

        foreach (self::surface($model)->services as $index => $service) {
            preg_match_all('/^\t\tcase "([^"]+)":$/m', $entries[$index], $cases);

            $this->assertSame(array_map(static fn (Method $method): string => $method->name, $service->methods), $cases[1], $service->domain);
            $this->assertSame(count($service->methods), preg_match_all('/^\t\t\tc\.sent\(c\.client\.[A-Za-z0-9_]+\.[A-Za-z0-9_]+\(c\.ctx[,)]/m', $entries[$index]), $service->domain);
            $this->assertSame(count($service->methods), substr_count($entries[$index], 'c.sent('), $service->domain);
        }
    }

    public function test_a_case_reads_its_path_arguments_and_every_field_of_its_input_by_name(): void
    {
        $this->assertSame([
            "\t\tcase \"update\":",
            "\t\t\tvar input api.ThingsUpdateThingInput",
            "\t\t\tc.optional(\"name\", &input.Name)",
            "\t\t\tc.sent(c.client.Things.Update(c.ctx, positional[string](c, \"id\"), input))",
        ], self::arm('things', 'Things', 'update'));

        $this->assertSame([
            "\t\tcase \"create\":",
            "\t\t\tvar input api.ThingsCreateThingInput",
            "\t\t\tc.required(\"name\", &input.Name)",
            "\t\t\tc.optional(\"note\", &input.Note)",
            "\t\t\tc.required(\"tags\", &input.Tags)",
            "\t\t\tc.optional(\"weight\", &input.Weight)",
            "\t\t\tc.sent(c.client.Things.Create(c.ctx, input))",
        ], self::arm('things', 'Things', 'create'));
    }

    /**
     * Go has no literal that must name every field of a struct, so the table could leave a field out and compile.
     * Every argument of every method is read or fixed, unless the method binds it and it is optional.
     */
    #[DataProvider('models')]
    public function test_every_argument_a_caller_gives_is_read_once(string $model): void
    {
        foreach (self::surface($model)->services as $service) {
            foreach ($service->methods as $method) {
                $arm = implode("\n", self::arm($model, $service->domain, $method->name));
                $where = "{$service->domain}.{$method->name}";

                foreach ($method->request->pathArgs as $arg) {
                    $this->assertSame(
                        array_key_exists($arg->name, $method->binds) ? 0 : 1,
                        preg_match_all('/positional\[[A-Za-z0-9.]+\]\(c, "'.preg_quote($arg->name, '/').'"\)/', $arm),
                        "{$where}: the path argument {$arg->name}",
                    );
                }

                foreach ([...$method->request->body->args, ...$method->request->queryArgs] as $arg) {
                    $bound = array_key_exists($arg->name, $method->binds);
                    $read = preg_match_all('/^\t\t\tc\.(?:required|optional|file)\("'.preg_quote($arg->name, '/').'", &input\.[A-Za-z0-9_]+\)$/m', $arm);

                    $this->assertSame($bound ? 0 : 1, $read, "{$where}: the argument {$arg->name}");
                }

                $this->assertSame(
                    count(array_filter(
                        [...$method->request->body->args, ...$method->request->queryArgs],
                        static fn (Arg $arg): bool => $arg->required && array_key_exists($arg->name, $method->binds),
                    )),
                    substr_count($arm, "\t\t\tc.fixed("),
                    "{$where}: a field fixed for each required argument the method binds",
                );
            }
        }
    }

    public function test_a_path_argument_is_read_as_its_type(): void
    {
        $this->assertSame([
            "\t\tcase \"get\":",
            "\t\t\tc.sent(c.client.Nodes.Get(c.ctx, positional[string](c, \"node\"), positional[int64](c, \"position\"), positional[api.Shade](c, \"shade\"), positional[api.Rank](c, \"rank\")))",
        ], self::arm('stress', 'Nodes', 'get'));
    }

    public function test_the_file_of_an_upload_is_read_as_a_file(): void
    {
        $arm = implode("\n", self::arm('things', 'Uploads', 'createUpload'));

        $this->assertStringContainsString("\t\t\tc.file(\"file\", &input.File)\n", $arm);
        $this->assertStringContainsString("\t\t\tc.required(\"tags\", &input.Tags)\n", $arm);
        $this->assertStringNotContainsString('fileName', $arm, 'the name of the file is part of the file a case gives');
    }

    /**
     * A case holds no value for a bound argument (the PHP method does not take one), so the table reads none.
     */
    public function test_a_bound_argument_is_not_read_from_a_case(): void
    {
        $this->assertSame([
            "\t\tcase \"publish\":",
            "\t\t\tvar input api.ThingsPublishThingInput",
            "\t\t\tc.optional(\"mode\", &input.Mode)",
            "\t\t\tc.sent(c.client.Things.Publish(c.ctx, positional[string](c, \"thing\"), input))",
        ], self::arm('things', 'Things', 'publish'), 'an optional field is left out, and the method fills it in');

        $required = implode("\n", self::arm('stress', 'Nodes', 'createFixed'));

        $this->assertStringContainsString("\t\t\tc.fixed(\"\\\"fixed\\\"\", &input.Name)\n", $required, 'a required field has to be the bound value already');
        $this->assertStringContainsString("\t\t\tc.fixed(\"\\\"dark-blue\\\"\", &input.Kind)\n", $required);
        $this->assertStringContainsString("\t\t\tc.fixed(\"7\", &input.Count)\n", $required);
        $this->assertStringNotContainsString('c.required("name"', $required);

        $this->assertSame([
            "\t\tcase \"getFirstRed\":",
            "\t\t\tc.sent(c.client.Nodes.GetFirstRed(c.ctx, positional[string](c, \"node\")))",
        ], self::arm('stress', 'Nodes', 'getFirstRed'), 'a bound path argument is not a parameter of the method');
    }

    /**
     * A case names a domain and a method as the surface does. The table matches those as strings, and calls the
     * client by the names Go gives them.
     */
    public function test_a_method_is_matched_by_the_surfaces_name_and_called_by_the_go_name(): void
    {
        $stress = GoClientModels::files('stress')[TableWriter::PATH];

        $this->assertStringContainsString("\n\t\"ApiKeys\": func(c *call) {\n", $stress);
        $this->assertSame([
            "\t\tcase \"getHttpUrl\":",
            "\t\t\tc.sent(c.client.APIKeys.GetHTTPURL(c.ctx, positional[string](c, \"key_id\"), positional[string](c, \"uuid\"), positional[string](c, \"apiUrl\")))",
        ], self::arm('stress', 'ApiKeys', 'getHttpUrl'));

        // A method named for a keyword of Go is only ever a string here, beside the keyword itself.
        $this->assertSame(["\t\tcase \"default\":", "\t\t\tc.sent(c.client.Select.Default(c.ctx))"], self::arm('stress', 'Select', 'default'));
        $this->assertSame(["\t\tcase \"type\":", "\t\t\tc.sent(c.client.Select.Type(c.ctx))"], self::arm('stress', 'Select', 'type'));
    }

    /**
     * An import nothing uses does not compile.
     */
    public function test_the_file_imports_the_api_package_only_when_an_entry_names_it(): void
    {
        $get = static fn (string $path, array $arguments): Method => new Method(
            'get',
            new Request('GET '.$path, 'GET', $path, 'GetThing', $arguments, [], new Body(BodyKind::None)),
            [],
            new Returns(ReturnsKind::Raw),
            [],
            '',
        );
        $kind = new Arg('kind', 'kind', new SurfaceType(TypeKind::Enum, null, 'Kind'), true, null, ArgLocation::Path);
        $id = new Arg('id', 'id', SurfaceType::of(TypeKind::String), true, null, ArgLocation::Path);
        $enums = [new EnumType('Kind', 'KindEnum', 'string', ['a', 'b'])];
        $table = static fn (Method $method): string => (new GoClientGenerator)->emit(
            new Surface(SurfaceResolver::CONTRACT, [new Service('Things', [$method])], [], $enums, []),
        )[TableWriter::PATH];

        $nothing = $table($get('/things', []));

        $this->assertStringNotContainsString("\nimport ", $nothing);
        $this->assertStringNotContainsString('api.', $nothing);
        $this->assertStringContainsString("\t\t\tc.sent(c.client.Things.Get(c.ctx))\n", $nothing);

        $plain = $table($get('/things/{id}', [$id]));

        $this->assertStringNotContainsString("\nimport ", $plain);
        $this->assertStringNotContainsString('api.', $plain);
        $this->assertStringContainsString("\t\t\tc.sent(c.client.Things.Get(c.ctx, positional[string](c, \"id\")))\n", $plain);

        $typed = $table($get('/things/{kind}', [$kind]));

        $this->assertStringContainsString("\npackage conformance\n\nimport \"".GoClientGenerator::MODULE."/api\"\n\n", $typed);
        $this->assertStringContainsString("\t\t\tc.sent(c.client.Things.Get(c.ctx, positional[api.Kind](c, \"kind\")))\n", $typed);
    }

    public function test_a_surface_with_no_service_has_an_empty_table_and_no_import(): void
    {
        $table = (new GoClientGenerator)->emit(new Surface(SurfaceResolver::CONTRACT, [], [], [], []))[TableWriter::PATH];

        $this->assertStringStartsWith(GoClientGenerator::HEADER."\n\npackage conformance\n\n// table is ", $table);
        $this->assertStringNotContainsString("\nimport ", $table);
        $this->assertStringEndsWith("\nvar table = map[string]func(c *call){}\n", $table);
    }

    /**
     * The table is compiled outside the `api` package, so it names the module once more than the client does.
     */
    public function test_the_module_option_changes_one_line_of_the_table(): void
    {
        [$model, $options] = ThingsKit::kit();
        $surface = SurfaceResolver::resolve($model, $options);
        $default = (new GoClientGenerator)->emit($surface)[TableWriter::PATH];
        $moved = (new GoClientGenerator)->emit($surface, [], 'example.test/acme/splicewire/v2')[TableWriter::PATH];

        $this->assertSame(
            ['import "'.GoClientGenerator::MODULE.'/api"'],
            array_values(array_diff(explode("\n", $default), explode("\n", $moved))),
        );
        $this->assertSame(
            ['import "example.test/acme/splicewire/v2/api"'],
            array_values(array_diff(explode("\n", $moved), explode("\n", $default))),
        );
        $this->assertSame($default, (new GoClientGenerator)->emit($surface, [], GoClientGenerator::MODULE)[TableWriter::PATH], 'the default is the module the repository commits');
    }

    public function test_the_stack_reads_the_module_from_its_options(): void
    {
        [$model, $options] = ThingsKit::kit();
        $files = (new GoClientGenerator)->invoke(['model' => $model, 'options' => ['module' => 'example.test/acme/wire'] + $options])['files'];

        $this->assertStringContainsString("\nimport \"example.test/acme/wire/api\"\n", $files[TableWriter::PATH]);
    }

    public function test_a_denied_domain_has_no_entry(): void
    {
        [$model, $options] = ThingsKit::kit();
        $files = (new GoClientGenerator)->emit(SurfaceResolver::resolve($model, $options), ['api/uploads_service.go']);

        $this->assertArrayNotHasKey('api/uploads_service.go', $files);
        $this->assertStringNotContainsString('Uploads', $files[TableWriter::PATH]);
        $this->assertStringContainsString("\n\t\"Things\": func(c *call) {\n", $files[TableWriter::PATH]);
    }

    /**
     * `gofmt` leaves a long line of code as it is, and wraps no comment. The comment is held to the width the
     * repository writes its own to; the toolchain proof runs `gofmt` itself, and this fails without a toolchain.
     */
    #[DataProvider('models')]
    public function test_no_line_of_the_comment_is_past_the_width(string $model): void
    {
        foreach (explode("\n", GoClientModels::files($model)[TableWriter::PATH]) as $number => $line) {
            if (str_starts_with(ltrim($line, "\t"), '//')) {
                $this->assertLessThanOrEqual(100, strlen($line), 'line '.($number + 1).': '.$line);
            }
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function models(): array
    {
        return array_combine(GoClientModels::NAMES, array_map(static fn (string $model): array => [$model], GoClientModels::NAMES));
    }

    private static function surface(string $model): Surface
    {
        return match ($model) {
            'things' => SurfaceResolver::resolve(ThingsKit::kit()[0], ThingsKit::kit()[1]),
            'stress' => StressSurface::surface(),
            default => SurfaceResolver::resolve(FlagshipSdkFixture::model(), FlagshipSdkFixture::options()),
        };
    }

    /**
     * The lines of the one `case` of a model's table for a method of a domain.
     *
     * @return list<string>
     */
    private static function arm(string $model, string $domain, string $method): array
    {
        $lines = explode("\n", GoClientModels::files($model)[TableWriter::PATH]);
        $entry = array_keys($lines, "\t\"".$domain.'": func(c *call) {', true);

        self::assertCount(1, $entry, "one entry for [{$domain}] in the table of [{$model}]");

        $from = $entry[0];

        // An entry ends at its closing line, and so does the file: a case that is not there is a failure, not a wait.
        while (($lines[$from] ?? "\t},") !== "\t\tcase \"".$method.'":') {
            self::assertNotSame("\t},", $lines[$from] ?? "\t},", "a case for [{$method}] of [{$domain}] in the table of [{$model}]");
            $from++;
        }

        $to = $from + 1;

        while (! str_starts_with($lines[$to] ?? "\t},", "\t\tcase ") && ($lines[$to] ?? "\t},") !== "\t\tdefault:") {
            self::assertNotSame("\t},", $lines[$to] ?? "\t},", "the cases of [{$domain}] end at a default in the table of [{$model}]");
            $to++;
        }

        return array_slice($lines, $from, $to - $from);
    }
}
