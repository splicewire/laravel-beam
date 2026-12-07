<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot\Rust;

use InvalidArgumentException;
use Splicewire\Beam\Codegen\Polyglot\Rust\RustClientGenerator;
use Splicewire\Beam\Codegen\Polyglot\SurfaceResolver;
use Splicewire\Beam\Tests\Codegen\Polyglot\FlagshipSdkFixture;
use Splicewire\Beam\Tests\Codegen\Polyglot\ThingsKit;

/**
 * The surfaces the Rust emitter is proved on, by name. The golden test, its regeneration command and the toolchain
 * proof all take their files from here, so the bytes that are compared are the bytes that are compiled.
 *
 * - `things`: the kit the resolver's own tests are written on; small enough to read whole.
 * - `stress`: {@see StressSurface}, built by hand for the branches no model reaches.
 * - `flagship`: the frozen flagship fixture, which is what `splicewire/rust-connector` commits.
 */
final class RustClientModels
{
    public const NAMES = ['things', 'stress', 'flagship'];

    /** The model whose files `splicewire/rust-connector` commits. The crate's own examples name its services. */
    public const COMMITTED = 'flagship';

    /**
     * The generated files of a model, by path from the repository root.
     *
     * @return array<string, string>
     */
    public static function files(string $model): array
    {
        $generator = new RustClientGenerator;

        // The fixtures' own `deny` holds the PHP stack's globs, which are over PHP paths and are not carried over.
        return match ($model) {
            'things' => $generator->emit(SurfaceResolver::resolve(ThingsKit::kit()[0], ThingsKit::kit()[1])),
            'stress' => $generator->emit(StressSurface::surface()),
            'flagship' => $generator->emit(SurfaceResolver::resolve(FlagshipSdkFixture::model(), FlagshipSdkFixture::options())),
            default => throw new InvalidArgumentException("There is no model [{$model}]: ".implode(', ', self::NAMES).'.'),
        };
    }
}
