<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot\Rust;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Splicewire\Beam\Codegen\Polyglot\Rust\RustClientGenerator;
use Splicewire\Beam\Codegen\Polyglot\SurfaceResolver;
use Splicewire\Beam\Tests\Codegen\Polyglot\FlagshipSdkFixture;

/**
 * The Rust emitter writes what is committed, byte for byte, for each model of {@see RustClientModels}.
 *
 * This test never writes. When it fails, read the difference with `composer polyglot:rust-golden`, prove the new
 * bytes with `composer polyglot:rust-client -- <crate dir>`, and only then write them with
 * `composer polyglot:rust-golden -- --write`.
 */
final class RustClientGoldenTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function models(): array
    {
        return array_combine(RustClientModels::NAMES, array_map(static fn (string $model): array => [$model], RustClientModels::NAMES));
    }

    #[DataProvider('models')]
    public function test_the_emitter_writes_the_committed_files(string $model): void
    {
        $committed = RustClientGolden::committed($model);

        $this->assertNotSame([], $committed, "Nothing is committed for [{$model}]. Run `composer polyglot:rust-golden -- --write`.");
        $this->assertSame($committed, RustClientGolden::fresh($model));
    }

    #[DataProvider('models')]
    public function test_two_runs_write_the_same_bytes(string $model): void
    {
        $this->assertSame(RustClientModels::files($model), RustClientModels::files($model));
    }

    #[DataProvider('models')]
    public function test_the_manifest_lists_every_other_file_and_no_other(string $model): void
    {
        $files = RustClientModels::files($model);

        /** @var array{stack: string, contract: int, counts: array<string, int>, files: list<string>} $manifest */
        $manifest = json_decode($files['MANIFEST.json'], true, 8, JSON_THROW_ON_ERROR);

        $this->assertSame(['stack', 'contract', 'counts', 'files'], array_keys($manifest));
        $this->assertSame(RustClientGenerator::STACK, $manifest['stack']);
        $this->assertSame(SurfaceResolver::CONTRACT, $manifest['contract']);
        $this->assertSame(array_values(array_diff(array_keys($files), ['MANIFEST.json'])), $manifest['files']);

        $sorted = $manifest['files'];
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $manifest['files']);
    }

    #[DataProvider('models')]
    public function test_every_rust_file_says_it_is_generated_and_ends_with_one_newline(string $model): void
    {
        foreach (RustClientModels::files($model) as $path => $bytes) {
            $this->assertStringEndsWith("\n", $bytes, $path);
            $this->assertStringEndsNotWith("\n\n", $bytes, $path);
            $this->assertStringNotContainsString("\r", $bytes, $path);
            $this->assertStringNotContainsString("\t", $bytes, $path);
            $this->assertDoesNotMatchRegularExpression('/[ ]+$/m', $bytes, $path);

            if (str_ends_with($path, '.rs')) {
                $this->assertStringStartsWith(RustClientGenerator::HEADER."\n", $bytes, $path);
            }
        }
    }

    public function test_the_flagship_manifest_carries_the_fixtures_counts(): void
    {
        $surface = SurfaceResolver::resolve(FlagshipSdkFixture::model(), FlagshipSdkFixture::options());

        /** @var array{counts: array<string, int>, files: list<string>} $manifest */
        $manifest = json_decode(RustClientModels::files('flagship')['MANIFEST.json'], true, 8, JSON_THROW_ON_ERROR);

        $this->assertSame($surface->counts(), $manifest['counts']);
        // A module for each service, with `enums.rs`, `mod.rs` and `types.rs`, and the replay table.
        $this->assertCount($manifest['counts']['services'] + 4, $manifest['files']);
    }

    public function test_the_generator_and_a_resolved_surface_write_the_same_files(): void
    {
        $generator = new RustClientGenerator;
        $options = ['deny' => []] + FlagshipSdkFixture::options();

        $this->assertSame(
            RustClientModels::files('flagship'),
            $generator->invoke(['model' => FlagshipSdkFixture::model(), 'options' => $options])['files'],
        );
    }

    public function test_a_deny_glob_takes_away_a_service_module_and_nothing_else(): void
    {
        $surface = StressSurface::surface();
        $all = (new RustClientGenerator)->emit($surface);
        $denied = (new RustClientGenerator)->emit($surface, ['src/api/o_auth2_*.rs']);

        $this->assertSame(['src/api/o_auth2_clients.rs'], array_keys(array_diff_key($all, $denied)));
        $this->assertStringNotContainsString('o_auth2_clients', $denied['src/api/mod.rs']);
        $this->assertStringNotContainsString('o_auth2_clients', $denied['MANIFEST.json']);

        foreach (['src/api/enums.rs', 'src/api/types.rs', 'src/api/nodes.rs', 'src/api/match.rs'] as $path) {
            $this->assertSame($all[$path], $denied[$path], $path);
        }

        // The counts are the surface's, whatever was denied.
        $this->assertSame(
            json_decode($all['MANIFEST.json'], true, 8, JSON_THROW_ON_ERROR)['counts'],
            json_decode($denied['MANIFEST.json'], true, 8, JSON_THROW_ON_ERROR)['counts'],
        );
    }
}
