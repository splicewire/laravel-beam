<?php

namespace Splicewire\Beam\Testing;

use InvalidArgumentException;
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
            test: $test->nameWithDataSet(),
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

    /** The file the join key (ticket 02 U1) reads; measured against JUnit's `testcase file` by 10's proof. */
    private static function fileOf(TestCase $test): string
    {
        return (new ReflectionClass($test))->getFileName() ?: '';
    }
}
