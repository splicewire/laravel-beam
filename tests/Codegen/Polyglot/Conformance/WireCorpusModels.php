<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot\Conformance;

use InvalidArgumentException;
use Splicewire\Beam\Codegen\Polyglot\Conformance\CaseSet;
use Splicewire\Beam\Codegen\Polyglot\Conformance\CaseSynthesiser;
use Splicewire\Beam\Codegen\Polyglot\Surface\Surface;
use Splicewire\Beam\Codegen\Polyglot\SurfaceResolver;
use Splicewire\Beam\Tests\Codegen\Polyglot\FlagshipSdkFixture;
use Splicewire\Beam\Tests\Codegen\Polyglot\PolyglotModel;
use Splicewire\Beam\Tests\Codegen\Polyglot\ThingsKit;

/**
 * The models that have a wire corpus, by name. The recording command, the test of the committed corpus and the Rust
 * toolchain proof all take a model's cases and its PHP client from here.
 *
 * A model is here when it has a PHP client to record: `things` and `flagship`. The emitters' `stress` surface is
 * built by hand, has no model and so no PHP client, and has no corpus.
 */
final class WireCorpusModels
{
    public const NAMES = ['things', 'flagship'];

    /** Where the committed corpus of every model lives, one directory per model. */
    public const DIR = __DIR__.'/../Fixtures/conformance';

    public static function surface(string $model): Surface
    {
        return match ($model) {
            'things' => SurfaceResolver::resolve(ThingsKit::kit()[0], ThingsKit::kit()[1]),
            'flagship' => SurfaceResolver::resolve(FlagshipSdkFixture::model(), FlagshipSdkFixture::options()),
            default => throw new InvalidArgumentException("There is no corpus model [{$model}]: ".implode(', ', self::NAMES).'.'),
        };
    }

    /**
     * The generated PHP client of a model, by path under the client's namespace root.
     *
     * @return array<string, string>
     */
    public static function phpClient(string $model): array
    {
        return match ($model) {
            'things' => PolyglotModel::generate(ThingsKit::kit()[0], ThingsKit::kit()[1]),
            'flagship' => FlagshipSdkFixture::phpClient(),
            default => throw new InvalidArgumentException("There is no corpus model [{$model}]: ".implode(', ', self::NAMES).'.'),
        };
    }

    /**
     * The classes a model's PHP client expects its host to supply, by path from the root namespace. The kit maps its
     * records to `Acme\Wire` classes that exist nowhere, and the generated data classes extend them, so the corpus
     * supplies the two as empty stand-ins. The flagship fixture's are installed beside its connector.
     *
     * @return array<string, string>
     */
    public static function support(string $model): array
    {
        $standIn = static fn (string $class): string => "<?php\n\nnamespace Acme\\Wire;\n\nclass {$class}\n{\n"
            ."    public static function fromArray(array \$data): static\n    {\n        return new static;\n    }\n}\n";

        return $model === 'things'
            ? ['Acme/Wire/Thing.php' => $standIn('Thing'), 'Acme/Wire/ThingError.php' => $standIn('ThingError')]
            : [];
    }

    /**
     * @return list<CaseSet>
     */
    public static function sets(string $model): array
    {
        return (new CaseSynthesiser(self::surface($model)))->sets();
    }

    public static function dir(string $model): string
    {
        return self::DIR.'/'.$model;
    }
}
