<?php

namespace Splicewire\Beam\Testing;

use InvalidArgumentException;
use Pest\Exceptions\InvalidPestCommand;
use Pest\TestSuite as PestTestSuite;
use PHPUnit\Event\Code\TestDoxBuilder;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Splicewire\Beam\Flows\FlowCatalog;
use Splicewire\Beam\Flows\FlowDeclaration;

/**
 * The orchestration behind the {@see flow()} helper, kept off the global function so beam's own Pest suite
 * can drive it with a real {@see TestCase} (browser-journeys 10). For one shipped browser test it:
 * validates the key and role against the `beam.flows` declaration, requires the host test case to carry a
 * reset trait, writes one {@see FlowResultData} row to the run's gitignored `flow-results.jsonl` (and to the
 * run's kept copy, see {@see appendRow()}), SKIPS the test with the covering `BEAM.md` Deviation's reason when
 * one applies, SKIPS it as structurally absent when the flow's {@see Checkpoint} is not applicable here,
 * otherwise establishes that checkpoint (browser-journeys 16), and returns the {@see FlowScreenshot} with the
 * established subject. The test takes the capture through {@see FlowScreenshot::capture()}, which records the
 * page URL; committing a baseline is ticket 17.
 */
final class FlowRun
{
    /** Laravel's four database-reset traits; the host browser test case must use one (ticket 04 R9). */
    private const RESET_TRAITS = [
        'Illuminate\Foundation\Testing\RefreshDatabase',
        'Illuminate\Foundation\Testing\DatabaseTransactions',
        'Illuminate\Foundation\Testing\DatabaseMigrations',
        'Illuminate\Foundation\Testing\DatabaseTruncation',
    ];

    public static function record(TestCase $test, string $key, ?string $role, int $width): FlowScreenshot
    {
        Flow::assertValidKey($key);

        $catalog = app(FlowCatalog::class);
        $declarations = $catalog->declarations($key);

        if ($declarations === []) {
            throw new InvalidArgumentException(
                "flow '{$key}' is not declared in this host's beam.flows catalog — a shipped test names only a declared flow."
            );
        }

        $declaration = $declarations[0];
        Flow::assertRoleDeclared($declaration, $role);
        self::assertResetTrait($test::class);

        $covering = beam_manifest()->covering($key);
        $outcome = FlowOutcome::Entered;
        $reason = null;

        if ($covering !== null) {
            $outcome = FlowOutcome::SkippedDeviation;
            $reason = is_string($covering['note'] ?? null) ? trim((string) $covering['note']) : "flow '{$key}' is declared off in BEAM.md.";
        } elseif ($declaration->checkpoint !== null) {
            $absence = app(CheckpointEstablisher::class)->absence($declaration->checkpoint);

            if ($absence !== null) {
                $outcome = FlowOutcome::SkippedAbsent;
                $reason = "structurally absent: {$absence}";
            }
        }

        $row = new FlowResultData(
            flow: $key,
            role: $role,
            package: $catalog->registrantOf($key) ?? 'unknown',
            file: self::fileOf($test),
            test: self::testOf($test),
            outcome: $outcome,
            reason: $reason,
        );

        self::appendRow($row);

        if ($reason !== null) {
            Assert::markTestSkipped($reason);
        }

        return new FlowScreenshot(
            Flow::screenshotName($key, $role, $width),
            entry: $row,
            subject: self::establish($declaration, $role),
        );
    }

    /**
     * Establish the flow's applicable checkpoint (browser-journeys 16): its roles must cover the flow's, its
     * chain seeds root first, and a role that yields no subject FAILS ("established no subject for role R").
     */
    private static function establish(FlowDeclaration $declaration, ?string $role): ?CheckpointSubject
    {
        if ($declaration->checkpoint === null) {
            return null;
        }

        $establisher = app(CheckpointEstablisher::class);
        $establisher->assertCoversRoles($declaration);
        $subject = $establisher->establish($declaration->checkpoint, $role);

        if ($role !== null && $subject === null) {
            Assert::fail("checkpoint {$declaration->checkpoint} established no subject for role {$role} (flow '{$declaration->key}').");
        }

        return $subject;
    }

    /** The host test case must use one of Laravel's four reset traits (ticket 04 R9). */
    public static function assertResetTrait(string $testCaseClass): void
    {
        $traits = array_keys(class_uses_recursive($testCaseClass));

        if (array_intersect($traits, self::RESET_TRAITS) === []) {
            throw new InvalidArgumentException(
                "the browser test case {$testCaseClass} uses none of Laravel's reset traits (".
                implode(', ', array_map(static fn (string $t): string => class_basename($t), self::RESET_TRAITS)).
                ') — the flow helper requires one so shipped suites do not each declare their own.'
            );
        }
    }

    /** The run-scoped, gitignored results file beside the screenshots: `tests/Browser/Screenshots/flow-results.jsonl`. */
    public static function resultsPath(): string
    {
        return base_path('tests/Browser/Screenshots/flow-results.jsonl');
    }

    /**
     * Where each run's rows are also kept, one `<run id>.jsonl` per run (browser-journeys 35, finding 3).
     * pest-plugin-browser deletes `flow-results.jsonl` at the next run's start; this copy survives it.
     * Laravel's stock `storage/framework/testing/.gitignore` (`*`) ignores it in every mounting host
     * (measured 2026-12-03).
     */
    public static function keptRunsDir(): string
    {
        return storage_path('framework/testing/browser-runs');
    }

    /** How many kept per-run files survive; the oldest beyond this are removed when a new run opens. */
    public const KEPT_RUNS = 20;

    /**
     * Append one row to the run's results file and to its kept per-run file, under one exclusive lock.
     *
     * The first writer of a run finds no header in `flow-results.jsonl` (the plugin deleted the file at the
     * run's start), so it opens the run: it writes a header row `{"run": "<id>", "started": "<ISO 8601>"}`,
     * starts the kept file with the same header, and prunes the kept directory. A later writer, in this
     * process or a parallel worker, reads the run id from that header under the same lock. The header has
     * no `outcome`, so a reader that keeps only `entered` rows skips it.
     */
    public static function appendRow(FlowResultData $row): void
    {
        $path = self::resultsPath();

        if (! is_dir($dir = dirname($path))) {
            @mkdir($dir, 0775, true);
        }

        $handle = fopen($path, 'c+');

        if ($handle === false) {
            throw new \RuntimeException("cannot open the browser run results file {$path}");
        }

        try {
            flock($handle, LOCK_EX);

            $run = self::currentRun($handle) ?? self::openRun($handle);

            $line = json_encode($row->toArray(), JSON_UNESCAPED_SLASHES)."\n";

            fseek($handle, 0, SEEK_END);
            fwrite($handle, $line);
            fflush($handle);

            if (! is_dir($kept = self::keptRunsDir())) {
                @mkdir($kept, 0775, true);
            }

            file_put_contents("{$kept}/{$run}.jsonl", $line, FILE_APPEND);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * The run id of the first header row in the locked results file, or null when it has none yet.
     *
     * @param  resource  $handle
     */
    private static function currentRun($handle): ?string
    {
        rewind($handle);

        while (($line = fgets($handle)) !== false) {
            $row = json_decode($line, true);

            if (is_array($row) && is_string($row['run'] ?? null) && ! isset($row['outcome'])) {
                return $row['run'];
            }
        }

        return null;
    }

    /**
     * Open a new run on the locked results handle: write its header, start its kept file, prune old kept
     * files. A results file that already holds header-less rows (written before run headers existed) keeps
     * them; the header is appended after them and the run is still identified.
     *
     * @param  resource  $handle
     */
    private static function openRun($handle): string
    {
        $run = gmdate('Ymd\THis\Z').'-'.bin2hex(random_bytes(4));
        $header = json_encode(['run' => $run, 'started' => gmdate('Y-m-d\TH:i:s\Z')], JSON_UNESCAPED_SLASHES)."\n";

        fseek($handle, 0, SEEK_END);
        fwrite($handle, $header);
        fflush($handle);

        $kept = self::keptRunsDir();

        if (! is_dir($kept)) {
            @mkdir($kept, 0775, true);
        }

        file_put_contents("{$kept}/{$run}.jsonl", $header);

        // Run ids start with a UTC timestamp, so name order is run order; mtime is not used.
        $files = glob($kept.'/*.jsonl') ?: [];
        sort($files);

        foreach (array_slice($files, 0, max(0, count($files) - self::KEPT_RUNS)) as $old) {
            @unlink($old);
        }

        return $run;
    }

    /**
     * The row's `file`, half of the Sweep's join key (ticket 02 U1; browser-journeys 22): for a Pest test, the
     * test file relative to Pest's root path, which equals JUnit's `testcase@file` up to its first `::` (and
     * `testsuite@file`). Pest's JUnit converter writes that prefix from the class TestDox, which is the test's
     * file, relative to the same root. A plain PHPUnit test keeps its class file, relative to that root.
     */
    private static function fileOf(TestCase $test): string
    {
        $file = self::isPestTest($test)
            ? TestDoxBuilder::fromTestCase($test)->prettifiedClassName()
            : ((new ReflectionClass($test))->getFileName() ?: '');

        return self::relativeToRoot($file);
    }

    /**
     * The row's `test`, the other half of the join key: for a Pest test, the TestDox method name PHPUnit
     * builds for this test case, which is what Pest's JUnit converter writes as `testcase@name` (the
     * description, plus ` with data set "…"` for a dataset case). A plain PHPUnit test keeps
     * nameWithDataSet(). Measured against pest 4 JUnit, serial and --parallel (browser-journeys 22).
     */
    private static function testOf(TestCase $test): string
    {
        return self::isPestTest($test)
            ? TestDoxBuilder::fromTestCase($test)->prettifiedMethodName()
            : $test->nameWithDataSet();
    }

    private static function isPestTest(TestCase $test): bool
    {
        return method_exists($test, 'getPrintableTestCaseMethodName') && class_exists(TestDoxBuilder::class);
    }

    /** Strip the run's root (Pest's root path, else the working directory) the way Pest's converter does. */
    private static function relativeToRoot(string $path): string
    {
        $root = self::runRoot();

        return $root !== '' && str_starts_with($path, $root.DIRECTORY_SEPARATOR)
            ? substr($path, strlen($root) + 1)
            : $path;
    }

    /**
     * Pest's root path when a Pest suite is running, else the working directory. Pest may be installed while plain
     * PHPUnit runs; then nothing has initialized Pest's suite and TestSuite::getInstance() throws InvalidPestCommand.
     */
    private static function runRoot(): string
    {
        if (class_exists(PestTestSuite::class)) {
            try {
                return PestTestSuite::getInstance()->rootPath;
            } catch (InvalidPestCommand) {
                // installed, not running: fall through to the working directory
            }
        }

        return (string) getcwd();
    }
}
