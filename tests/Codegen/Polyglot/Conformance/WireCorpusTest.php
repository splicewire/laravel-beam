<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot\Conformance;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Splicewire\Beam\Codegen\Polyglot\Conformance\Corpus;
use Splicewire\Beam\Codegen\Polyglot\SurfaceResolver;

/**
 * The committed wire corpus is the one the synthesiser writes now, for each model of {@see WireCorpusModels}.
 *
 * This test records nothing and never writes. It holds the half of the corpus this package can make on its own: the
 * files, the cases, their arguments and their order, byte for byte, with the committed requests carried over. The
 * other half, that each request is what the PHP client sends, needs the PHP client to run, and is
 * `composer polyglot:wire-corpus -- --autoload=<vendor/autoload.php>`: it records again and names every case that
 * differs. When this test fails, read the difference with that command and write it with `--write`.
 */
final class WireCorpusTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function models(): array
    {
        return array_combine(WireCorpusModels::NAMES, array_map(static fn (string $model): array => [$model], WireCorpusModels::NAMES));
    }

    #[DataProvider('models')]
    public function test_one_file_is_committed_for_each_service_and_no_other(string $model): void
    {
        $written = array_map(static fn ($set): string => Corpus::file($set->domain), WireCorpusModels::sets($model));
        $committed = array_map('basename', glob(WireCorpusModels::dir($model).'/*') ?: []);
        sort($written);
        sort($committed);

        $this->assertNotSame([], $committed, "Nothing is committed for [{$model}]. Run `composer polyglot:wire-corpus -- --autoload=<vendor/autoload.php> --write`.");
        $this->assertSame($written, $committed);
    }

    #[DataProvider('models')]
    public function test_the_committed_cases_are_the_ones_written_now(string $model): void
    {
        foreach (WireCorpusModels::sets($model) as $set) {
            $committed = self::committed($model, $set->domain);

            $this->assertSame($committed, Corpus::encode($set, Corpus::expects($committed)), "{$model} {$set->domain}");
        }
    }

    #[DataProvider('models')]
    public function test_every_committed_case_holds_the_request_the_client_sent(string $model): void
    {
        foreach (WireCorpusModels::sets($model) as $set) {
            $file = json_decode(self::committed($model, $set->domain), true, 512, JSON_THROW_ON_ERROR);

            $this->assertSame(['contract', 'domain', 'cases', 'uncased'], array_keys($file));
            $this->assertSame(SurfaceResolver::CONTRACT, $file['contract']);
            $this->assertSame($set->domain, $file['domain']);

            foreach ($file['cases'] as $case) {
                $this->assertSame(['id', 'request', 'method', 'auth', 'arguments', 'expect'], array_keys($case), $case['id']);
                $this->assertSame(Corpus::EXPECT, array_keys($case['expect']), $case['id']);
                $this->assertSame(explode(' ', $case['request'])[0], $case['expect']['method'], $case['id']);
                $this->assertStringStartsWith('/', $case['expect']['path'], $case['id']);
                $this->assertContains($case['expect']['body']['kind'], ['none', 'json', 'multipart'], $case['id']);

                // The client a case is sent by is the one its `auth` names: never both tokens, and neither for `none`.
                $headers = $case['expect']['headers'];
                $this->assertSame('application/json', $headers['accept'] ?? null, $case['id']);
                $this->assertSame($case['auth'] === 'bearer' ? 'Bearer '.Corpus::TOKEN : null, $headers['authorization'] ?? null, $case['id']);
                $this->assertSame($case['auth'] === 'guest' ? Corpus::GUEST_TOKEN : null, $headers['x-guest-token'] ?? null, $case['id']);
            }
        }
    }

    /**
     * Scope: the committed corpus of each model. Unit: files, cases, and methods with no case.
     */
    public function test_the_size_of_the_committed_corpus(): void
    {
        $sizes = [];

        foreach (WireCorpusModels::NAMES as $model) {
            $sizes[$model] = ['files' => 0, 'cases' => 0, 'uncased' => 0];

            foreach (glob(WireCorpusModels::dir($model).'/*.json') ?: [] as $path) {
                $file = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
                $sizes[$model]['files']++;
                $sizes[$model]['cases'] += count($file['cases']);
                $sizes[$model]['uncased'] += count($file['uncased']);
            }
        }

        $this->assertSame([
            'things' => ['files' => 2, 'cases' => 24, 'uncased' => 0],
            'flagship' => ['files' => 24, 'cases' => 210, 'uncased' => 0],
        ], $sizes);
    }

    public function test_a_committed_argument_that_is_not_the_one_written_now_is_a_difference(): void
    {
        $set = WireCorpusModels::sets('things')[0];
        $committed = self::committed('things', $set->domain);
        $edited = str_replace('"thingId": "thing-id-1"', '"thingId": "thing-id-2"', $committed, $count);

        $this->assertSame(1, $count);
        $this->assertNotSame($edited, Corpus::encode($set, Corpus::expects($edited)));
        $this->assertSame(
            ['Things.get.minimal: the committed case is not the one recorded now'],
            Corpus::differences($set->domain, $edited, Corpus::encode($set, Corpus::expects($edited))),
        );
    }

    public function test_a_recorded_request_that_changes_is_a_difference_by_case(): void
    {
        $set = WireCorpusModels::sets('things')[0];
        $committed = self::committed('things', $set->domain);
        $expects = Corpus::expects($committed);
        $expects['Things.list.full'] = (object) ['method' => 'GET', 'path' => '/things', 'query' => [['query', 'q-1']], 'headers' => (object) [], 'body' => ['kind' => 'none']];

        $this->assertSame(
            ['Things.list.full: the committed case is not the one recorded now'],
            Corpus::differences($set->domain, $committed, Corpus::encode($set, $expects)),
        );
        $this->assertSame([], Corpus::differences($set->domain, $committed, $committed));
    }

    public function test_a_case_that_comes_or_goes_is_a_difference_by_case(): void
    {
        $set = WireCorpusModels::sets('things')[0];
        $committed = self::committed('things', $set->domain);
        $file = json_decode($committed, false, 512, JSON_THROW_ON_ERROR);
        $gone = array_shift($file->cases);
        $without = json_encode($file, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";

        $this->assertSame('Things.list.minimal', $gone->id);
        $this->assertSame(['Things.list.minimal: the committed corpus has no such case'], Corpus::differences($set->domain, $without, $committed));
        $this->assertSame(['Things.list.minimal: the committed corpus holds a case that is no longer written'], Corpus::differences($set->domain, $committed, $without));
    }

    public function test_the_same_cases_in_another_order_are_a_difference_of_the_file(): void
    {
        $set = WireCorpusModels::sets('things')[0];
        $committed = self::committed('things', $set->domain);
        $file = json_decode($committed, false, 512, JSON_THROW_ON_ERROR);
        $file->cases = array_reverse($file->cases);
        $reversed = json_encode($file, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";

        $this->assertSame(
            ['Things: the committed file differs outside its cases (their order, or the methods without one)'],
            Corpus::differences($set->domain, $reversed, $committed),
        );
    }

    public function test_a_case_with_no_recorded_request_is_not_written(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The case Things.list.minimal has no recorded request.');

        Corpus::encode(WireCorpusModels::sets('things')[0], []);
    }

    public function test_an_empty_object_and_an_empty_list_stay_apart(): void
    {
        $set = WireCorpusModels::sets('things')[0];
        $expects = Corpus::expects(self::committed('things', $set->domain));
        $expects['Things.list.minimal'] = (object) ['body' => (object) ['kind' => 'json', 'json' => (object) ['object' => (object) [], 'list' => [], 'whole' => 2.0]]];
        $text = Corpus::encode($set, $expects);

        $this->assertStringContainsString('"object": {}', $text);
        $this->assertStringContainsString('"list": []', $text);
        $this->assertStringContainsString('"whole": 2.0', $text);
        $this->assertSame($text, Corpus::encode($set, Corpus::expects($text)));
    }

    private static function committed(string $model, string $domain): string
    {
        $path = WireCorpusModels::dir($model).'/'.Corpus::file($domain);

        self::assertFileExists($path, 'Run `composer polyglot:wire-corpus -- --autoload=<vendor/autoload.php> --write`.');

        return (string) file_get_contents($path);
    }
}
