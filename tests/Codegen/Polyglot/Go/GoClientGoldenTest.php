<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot\Go;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Splicewire\Beam\Codegen\Polyglot\Go\GoClientGenerator;
use Splicewire\Beam\Codegen\Polyglot\Go\TableWriter;
use Splicewire\Beam\Codegen\Polyglot\SurfaceResolver;
use Splicewire\Beam\Tests\Codegen\Polyglot\FlagshipSdkFixture;

/**
 * The Go emitter writes what is committed, byte for byte, for each model of {@see GoClientModels}.
 *
 * This test never writes. When it fails, read the difference with `composer polyglot:go-golden`, prove the new
 * bytes with `composer polyglot:go-client -- <module dir>`, and only then write them with
 * `composer polyglot:go-golden -- --write`.
 */
final class GoClientGoldenTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function models(): array
    {
        return array_combine(GoClientModels::NAMES, array_map(static fn (string $model): array => [$model], GoClientModels::NAMES));
    }

    #[DataProvider('models')]
    public function test_the_emitter_writes_the_committed_files(string $model): void
    {
        $committed = GoClientGolden::committed($model);

        $this->assertNotSame([], $committed, "Nothing is committed for [{$model}]. Run `composer polyglot:go-golden -- --write`.");
        $this->assertSame($committed, GoClientGolden::fresh($model));
    }

    #[DataProvider('models')]
    public function test_two_runs_write_the_same_bytes(string $model): void
    {
        $this->assertSame(GoClientModels::files($model), GoClientModels::files($model));
    }

    #[DataProvider('models')]
    public function test_the_manifest_lists_every_other_file_and_no_other(string $model): void
    {
        $files = GoClientModels::files($model);

        /** @var array{stack: string, contract: int, counts: array<string, int>, files: list<string>} $manifest */
        $manifest = json_decode($files['MANIFEST.json'], true, 8, JSON_THROW_ON_ERROR);

        $this->assertSame(['stack', 'contract', 'counts', 'files'], array_keys($manifest));
        $this->assertSame(GoClientGenerator::STACK, $manifest['stack']);
        $this->assertSame(SurfaceResolver::CONTRACT, $manifest['contract']);
        $this->assertSame(array_values(array_diff(array_keys($files), ['MANIFEST.json'])), $manifest['files']);

        $sorted = $manifest['files'];
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $manifest['files']);
    }

    #[DataProvider('models')]
    public function test_every_go_file_says_it_is_generated_and_ends_with_one_newline(string $model): void
    {
        foreach (GoClientModels::files($model) as $path => $bytes) {
            $this->assertStringEndsWith("\n", $bytes, $path);
            $this->assertStringEndsNotWith("\n\n", $bytes, $path);
            $this->assertStringNotContainsString("\r", $bytes, $path);
            $this->assertDoesNotMatchRegularExpression('/[ \t]+$/m', $bytes, $path);

            if (str_ends_with($path, '.go')) {
                // The blank line keeps the header from being read as the package's doc comment.
                $this->assertStringStartsWith(GoClientGenerator::HEADER."\n\n", $bytes, $path);
                // The client is the package `api`. The one generated file outside it is the table of the replay.
                $package = $path === TableWriter::PATH ? 'conformance' : 'api';
                $this->assertSame([$package], self::packages($bytes), $path);
                $this->assertSame($package, dirname($path), $path);

                // Go is indented with tabs, and `gofmt` holds it to that. A tab is never inside a line.
                $this->assertDoesNotMatchRegularExpression('/[^\t\n]\t/', $bytes, $path);
            } else {
                $this->assertStringNotContainsString("\t", $bytes, $path);
            }
        }
    }

    public function test_the_flagship_manifest_carries_the_fixtures_counts(): void
    {
        $surface = SurfaceResolver::resolve(FlagshipSdkFixture::model(), FlagshipSdkFixture::options());

        /** @var array{counts: array<string, int>, files: list<string>} $manifest */
        $manifest = json_decode(GoClientModels::files('flagship')['MANIFEST.json'], true, 8, JSON_THROW_ON_ERROR);

        $this->assertSame($surface->counts(), $manifest['counts']);
        // A file for each service, with `client.go`, `enums.go`, `types.go` and the table of the replay.
        $this->assertCount($manifest['counts']['services'] + 4, $manifest['files']);
        $this->assertContains(TableWriter::PATH, $manifest['files']);
    }

    public function test_the_generator_and_a_resolved_surface_write_the_same_files(): void
    {
        $generator = new GoClientGenerator;
        $options = ['deny' => []] + FlagshipSdkFixture::options();

        $this->assertSame(
            GoClientModels::files('flagship'),
            $generator->invoke(['model' => FlagshipSdkFixture::model(), 'options' => $options])['files'],
        );
    }

    /**
     * The client imports the runtime and the table imports the client, each by the module's path. Nothing else of a
     * generated file changes with the module.
     */
    public function test_the_module_option_is_the_import_path_of_the_runtime_and_of_the_client(): void
    {
        $surface = StressSurface::surface();
        $default = (new GoClientGenerator)->emit($surface);
        $moved = (new GoClientGenerator)->emit($surface, [], 'example.test/acme/splicewire/v2');

        $this->assertSame(array_keys($default), array_keys($moved));
        $this->assertStringContainsString("\t\"".GoClientGenerator::MODULE."/runtime\"\n", $default['api/client.go']);
        $this->assertStringContainsString("\t\"example.test/acme/splicewire/v2/runtime\"\n", $moved['api/client.go']);
        $this->assertStringContainsString("\nimport \"".GoClientGenerator::MODULE."/api\"\n", $default[TableWriter::PATH]);
        $this->assertStringContainsString("\nimport \"example.test/acme/splicewire/v2/api\"\n", $moved[TableWriter::PATH]);

        foreach ($default as $path => $bytes) {
            $import = $path === TableWriter::PATH ? 'api' : 'runtime';

            $this->assertSame(
                $bytes,
                str_replace('"example.test/acme/splicewire/v2/'.$import.'"', '"'.GoClientGenerator::MODULE.'/'.$import.'"', $moved[$path]),
                $path,
            );
            $this->assertSame(
                $bytes === $moved[$path] ? 0 : 1,
                substr_count($moved[$path], 'example.test/acme/splicewire/v2'),
                "{$path} names the module in the one import it has from it, and nowhere else",
            );
        }
    }

    public function test_a_deny_glob_takes_away_a_service_file_and_nothing_else(): void
    {
        $surface = StressSurface::surface();
        $all = (new GoClientGenerator)->emit($surface);
        $denied = (new GoClientGenerator)->emit($surface, ['api/o_auth2_*_service.go']);

        $this->assertSame(['api/o_auth2_clients_service.go'], array_keys(array_diff_key($all, $denied)));
        $this->assertStringContainsString('OAuth2Clients', $all['api/client.go']);
        $this->assertStringNotContainsString('OAuth2Clients', $denied['api/client.go']);
        $this->assertStringNotContainsString('o_auth2_clients', $denied['MANIFEST.json']);
        $this->assertStringContainsString('"OAuth2Clients": func(c *call) {', $all[TableWriter::PATH]);
        $this->assertStringNotContainsString('OAuth2Clients', $denied[TableWriter::PATH]);

        foreach (['api/enums.go', 'api/types.go', 'api/nodes_service.go', 'api/select_service.go', 'api/api_keys_service.go'] as $path) {
            $this->assertSame($all[$path], $denied[$path], $path);
        }

        // The counts are the surface's, whatever was denied.
        $this->assertSame(
            json_decode($all['MANIFEST.json'], true, 8, JSON_THROW_ON_ERROR)['counts'],
            json_decode($denied['MANIFEST.json'], true, 8, JSON_THROW_ON_ERROR)['counts'],
        );
    }

    /**
     * @return list<string> the name in each package clause of a file
     */
    private static function packages(string $bytes): array
    {
        preg_match_all('/^package (\S+)$/m', $bytes, $clauses);

        return $clauses[1];
    }
}
