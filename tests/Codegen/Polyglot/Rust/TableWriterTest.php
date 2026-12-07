<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot\Rust;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Splicewire\Beam\Codegen\Polyglot\Rust\RustClientGenerator;
use Splicewire\Beam\Codegen\Polyglot\Rust\TableWriter;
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
 * `tests/conformance/table.rs`: how the generated table calls each method with a case of the wire corpus.
 *
 * The golden test holds the bytes. These say what the bytes have to mean: a function and a test for each service, an
 * arm for each method, each argument read by the name a case gives it, and nothing read for an argument a method
 * binds. Whether the table compiles and replays the corpus is the toolchain proof's (`composer polyglot:rust-client`).
 */
final class TableWriterTest extends TestCase
{
    public function test_the_table_is_a_generated_file_and_the_manifest_lists_it(): void
    {
        $files = RustClientModels::files('things');
        $manifest = json_decode($files['MANIFEST.json'], true, 512, JSON_THROW_ON_ERROR);

        $this->assertStringStartsWith(RustClientGenerator::HEADER."\n", $files[TableWriter::PATH]);
        $this->assertContains(TableWriter::PATH, $manifest['files']);
        $this->assertSame(array_values(array_diff(array_keys($files), ['MANIFEST.json'])), $manifest['files']);
    }

    #[DataProvider('models')]
    public function test_each_service_has_one_function_and_one_test_that_replays_its_domain(string $model): void
    {
        $surface = self::surface($model);
        $table = RustClientModels::files($model)[TableWriter::PATH];

        preg_match_all('/^async fn ([^(]+)\(/m', $table, $functions);
        preg_match_all('/^    #\[test\]\n    fn ([^(]+)\(\) \{\n        super::replay::domain\(("[^"]+"), super::([^)]+)\);\n    \}$/m', $table, $tests);

        $this->assertCount(count($surface->services), $functions[1]);
        $this->assertSame($functions[1], array_values(array_unique($functions[1])), 'a function for each service, each once');
        $this->assertSame($functions[1], $tests[1], 'a test for each function, of its name');
        $this->assertSame($functions[1], $tests[3], 'each test replays its own function');
        $this->assertSame(
            array_map(static fn ($service): string => '"'.$service->domain.'"', $surface->services),
            $tests[2],
            'each test names its domain as the corpus does',
        );
        $this->assertSame(count($surface->services), substr_count($table, "\n    #[test]\n"), 'no test that is not a replay');
    }

    #[DataProvider('models')]
    public function test_each_method_has_one_arm_under_the_name_a_case_calls_it_by(string $model): void
    {
        $table = RustClientModels::files($model)[TableWriter::PATH];
        $functions = preg_split('/^async fn /m', $table);
        array_shift($functions);

        foreach (self::surface($model)->services as $index => $service) {
            preg_match_all('/^        "([^"]+)" => \{$/m', $functions[$index], $arms);

            $this->assertSame(array_map(static fn ($method): string => $method->name, $service->methods), $arms[1], $service->domain);
            $this->assertSame(1, substr_count($functions[$index], '        _ => replay::unknown("'.$service->domain.'", method),'), $service->domain);
            $this->assertSame(count($service->methods), substr_count($functions[$index], "\n\n            replay::sent(call.await)\n        }\n"), $service->domain);
        }
    }

    public function test_an_arm_reads_its_path_arguments_and_every_field_of_its_input_by_name(): void
    {
        $this->assertSame([
            '        "update" => {',
            '            let path_id: String = given.required("id")?;',
            '            let input = api::things::UpdateThingInput {',
            '                name: given.optional("name")?,',
            '            };',
            '            let call = service.update(&path_id, input);',
            '',
            '            replay::sent(call.await)',
            '        }',
        ], self::arm('things', 'update'));
    }

    public function test_a_path_argument_is_read_as_its_type_and_only_a_whole_number_is_passed_by_value(): void
    {
        $this->assertSame([
            '        "get" => {',
            '            let path_node: String = given.required("node")?;',
            '            let path_position: i64 = given.required("position")?;',
            '            let path_shade: api::enums::Shade = given.required("shade")?;',
            '            let path_rank: api::enums::Rank = given.required("rank")?;',
            '            let call = service.get(&path_node, path_position, &path_shade, &path_rank);',
            '',
            '            replay::sent(call.await)',
            '        }',
        ], self::arm('stress', 'get'));
    }

    public function test_the_file_of_an_upload_is_read_as_a_file(): void
    {
        $arm = implode("\n", self::arm('things', 'createUpload'));

        $this->assertStringContainsString('file: given.file("file")?,', $arm);
        $this->assertStringContainsString('tags: given.required("tags")?,', $arm);
        $this->assertStringNotContainsString('fileName', $arm, 'the name of the file is part of the file a case gives');
    }

    /**
     * A case holds no value for a bound argument (the PHP method does not take one), so the table reads none.
     */
    public function test_a_bound_argument_is_not_read_from_a_case(): void
    {
        $optional = implode("\n", self::arm('things', 'publish'));

        $this->assertStringContainsString("                r#async: None,\n", $optional, 'left out, and the method fills it in');
        $this->assertStringNotContainsString('given.optional("async")', $optional);

        $required = implode("\n", self::arm('stress', 'createFixed'));

        $this->assertStringContainsString('name: replay::fixed("\"fixed\"")?,', $required, 'a required field has to be the bound value already');
        $this->assertStringContainsString('count: replay::fixed("7")?,', $required);
        $this->assertStringNotContainsString('given.required("name")', $required);

        $this->assertSame([
            '        "getFirstRed" => {',
            '            let path_node: String = given.required("node")?;',
            '            let call = service.get_first_red(&path_node);',
            '',
            '            replay::sent(call.await)',
            '        }',
        ], self::arm('stress', 'getFirstRed'), 'a bound path argument is not a parameter of the method');
    }

    public function test_a_service_whose_methods_take_nothing_does_not_name_the_case_it_is_given(): void
    {
        $stress = RustClientModels::files('stress')[TableWriter::PATH];

        $this->assertSame(1, substr_count($stress, "\n    _given: &replay::Given,\n"));
        $this->assertSame(2, substr_count($stress, ' given: &replay::Given) -> replay::Outcome {'));
        $this->assertStringNotContainsString('_given', RustClientModels::files('things')[TableWriter::PATH]);
    }

    /**
     * An import nothing uses is a warning, and the toolchain proof builds with warnings denied.
     */
    public function test_the_file_imports_the_api_module_only_when_a_function_names_it(): void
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
        $table = static fn (Method $method): string => (new RustClientGenerator)->emit(
            new Surface(SurfaceResolver::CONTRACT, [new Service('Things', [$method])], [], $enums, []),
        )[TableWriter::PATH];

        $nothing = $table($get('/things', []));

        $this->assertStringContainsString("\nuse splicewire_connector::runtime;\n", $nothing);
        $this->assertStringNotContainsString('api::', $nothing);
        $this->assertStringContainsString(' _given: &replay::Given) -> replay::Outcome {', $nothing);

        $plain = $table($get('/things/{id}', [$id]));

        $this->assertStringContainsString("\nuse splicewire_connector::runtime;\n", $plain);
        $this->assertStringNotContainsString('api::', $plain);
        $this->assertStringContainsString(' given: &replay::Given) -> replay::Outcome {', $plain);

        $typed = $table($get('/things/{kind}', [$kind]));

        $this->assertStringContainsString("\nuse splicewire_connector::{api, runtime};\n", $typed);
        $this->assertStringContainsString('            let path_kind: api::enums::Kind = given.required("kind")?;', $typed);
    }

    public function test_a_surface_with_no_service_has_a_table_with_no_function_and_no_import(): void
    {
        $table = (new RustClientGenerator)->emit(new Surface(SurfaceResolver::CONTRACT, [], [], [], []))[TableWriter::PATH];

        $this->assertStringStartsWith(RustClientGenerator::HEADER."\n\n//! ", $table);
        $this->assertStringNotContainsString("\nuse ", $table);
        $this->assertStringNotContainsString('fn ', $table);
        $this->assertStringNotContainsString('mod ', $table);
    }

    public function test_a_module_named_for_a_keyword_is_written_raw_wherever_it_is_named(): void
    {
        $stress = RustClientModels::files('stress')[TableWriter::PATH];

        $this->assertStringContainsString("\nasync fn r#match(client: &runtime::Client, method: &str, given: &replay::Given) -> replay::Outcome {\n", $stress);
        $this->assertStringContainsString("\n    let service = client.r#match();\n", $stress);
        $this->assertStringContainsString("\n    fn r#match() {\n        super::replay::domain(\"Match\", super::r#match);\n", $stress);
    }

    /**
     * The table is compiled outside the crate, so it is the one generated file that names the crate.
     */
    public function test_the_crate_option_changes_one_line_of_one_file(): void
    {
        [$model, $options] = ThingsKit::kit();
        $surface = SurfaceResolver::resolve($model, $options);
        $default = (new RustClientGenerator)->emit($surface);
        $named = (new RustClientGenerator)->emit($surface, [], 'acme-wire_2');

        $changed = array_keys(array_filter($named, static fn (string $bytes, string $path): bool => $bytes !== $default[$path], ARRAY_FILTER_USE_BOTH));

        $this->assertSame(array_keys($default), array_keys($named));
        $this->assertSame([TableWriter::PATH], $changed);
        $this->assertSame(
            ['use splicewire_connector::{api, runtime};'],
            array_values(array_diff(explode("\n", $default[TableWriter::PATH]), explode("\n", $named[TableWriter::PATH]))),
        );
        $this->assertSame(
            ['use acme_wire_2::{api, runtime};'],
            array_values(array_diff(explode("\n", $named[TableWriter::PATH]), explode("\n", $default[TableWriter::PATH]))),
        );
        $this->assertSame($default, (new RustClientGenerator)->emit($surface, [], RustClientGenerator::CRATE), 'the default is the crate the repository commits');
    }

    public function test_the_stack_reads_the_crate_from_its_options(): void
    {
        [$model, $options] = ThingsKit::kit();
        $files = (new RustClientGenerator)->invoke(['model' => $model, 'options' => ['crate' => 'acme-wire'] + $options])['files'];

        $this->assertStringContainsString("\nuse acme_wire::{api, runtime};\n", $files[TableWriter::PATH]);
    }

    public function test_a_denied_domain_has_no_function_and_no_test(): void
    {
        [$model, $options] = ThingsKit::kit();
        $files = (new RustClientGenerator)->emit(SurfaceResolver::resolve($model, $options), ['src/api/uploads.rs']);

        $this->assertArrayNotHasKey('src/api/uploads.rs', $files);
        $this->assertStringNotContainsString('uploads', $files[TableWriter::PATH]);
        $this->assertStringContainsString("\nasync fn things(", $files[TableWriter::PATH]);
    }

    /**
     * No line of the table is longer than `rustfmt` lets a line be. The toolchain proof runs `rustfmt` itself; this
     * fails without a toolchain.
     */
    #[DataProvider('models')]
    public function test_no_line_is_past_the_width(string $model): void
    {
        foreach (explode("\n", RustClientModels::files($model)[TableWriter::PATH]) as $number => $line) {
            $this->assertLessThanOrEqual(100, strlen($line), 'line '.($number + 1).': '.$line);
            $this->assertSame(rtrim($line), $line, 'line '.($number + 1).' ends in a space');
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function models(): array
    {
        return array_combine(RustClientModels::NAMES, array_map(static fn (string $model): array => [$model], RustClientModels::NAMES));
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
     * The lines of the one arm of a model's table for a method of that name.
     *
     * @return list<string>
     */
    private static function arm(string $model, string $method): array
    {
        $lines = explode("\n", RustClientModels::files($model)[TableWriter::PATH]);
        $from = array_keys($lines, '        "'.$method.'" => {', true);

        self::assertCount(1, $from, "one arm for [{$method}] in the table of [{$model}]");

        $to = $from[0];

        while ($lines[$to] !== '        }') {
            $to++;
        }

        return array_slice($lines, $from[0], $to - $from[0] + 1);
    }
}
