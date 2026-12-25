<?php

namespace Splicewire\Beam\Tests\Console;

use Splicewire\Beam\Console\RecordBrowserBaselinesCommand;
use Splicewire\Beam\Flows\DeclaresFlows;
use Splicewire\Beam\Flows\FlowCatalog;
use Splicewire\Beam\Flows\FlowDeclaration;
use Splicewire\Beam\Flows\Gates\AlwaysOn;
use Splicewire\Beam\Testing\FlowOutcome;
use Splicewire\Beam\Tests\TestCase;

/**
 * browser-journeys 17, 25 and 35. The record command (`splicewire:beam:browser:record-baselines`) promotes
 * DECLARED-flow captures on the designated record host, gates every other host out of the write path, and
 * honours the manifest staleness guard. These tests EXERCISE the command against a fixture app tree: a git
 * repo with an initial commit, fresh captures, a run manifest, a real browser-runner layout that gate A asks
 * through Node, a pinned-Chromium dir, and the designation marker. They are not existence assertions.
 *
 * {@see test_promotes_a_declared_flow_capture_on_the_record_host} is the test that caught the dead
 * declared-flow filter (a STRING flow key strict-compared against Stringable `RegistryKey` objects, so
 * nothing was ever promoted).
 *
 * browser-journeys 35: captures land in `tests/Browser/Screenshots` and baselines in `tests/Browser/baselines`.
 * The old baseline name, `tests/Browser/screenshots`, folded onto the capture directory on the case-insensitive
 * record host, and the plugin's run-start clear deleted tracked baselines. With distinct names every promote is
 * a real copy into a distinct directory on any volume, so no test needs a case-sensitive scratch volume.
 *
 * HOST ASSUMPTION (honest): the write-path legs require the command's determinism signature, Darwin + arm64 +
 * a lock-pinned Chromium. The OS/arch leg is the host itself and cannot be toggled in-process, so the class
 * skips off a non-Darwin/arm64 host rather than passing vacuously. Gate A needs `node` and `git` on PATH.
 */
class RecordBrowserBaselinesCommandTest extends TestCase
{
    private const MARKER = 'BEAM_CORE_SCREENSHOT_RECORD_HOST';

    /** A synthetic Chromium revision that will not collide with any real ms-playwright cache dir. */
    private const REV = '7777777';

    /** Mirrors the command's RUN_WINDOW_SECONDS; a capture older than (manifest mtime - this) is stale. */
    private const RUN_WINDOW_SECONDS = 3600;

    private string $base;          // fake app base and git repo (drives base_path() via setBasePath)

    private string $shots;         // tests/Browser/Screenshots: captures + run manifest (gitignored)

    private string $baselines;     // tests/Browser/baselines: committed baselines

    private string $browsersRoot;  // PLAYWRIGHT_BROWSERS_PATH fixture root

    protected function setUp(): void
    {
        parent::setUp();

        if (PHP_OS_FAMILY !== 'Darwin' || php_uname('m') !== 'arm64') {
            $this->markTestSkipped('record-host gate tests assume the Darwin/arm64 record host (determinism leg A).');
        }

        $this->base = sys_get_temp_dir().'/bj35-rec-'.bin2hex(random_bytes(6));
        $this->shots = $this->base.'/tests/Browser/Screenshots';
        $this->baselines = $this->base.'/tests/Browser/baselines';
        $this->browsersRoot = $this->base.'/.ms-playwright';

        @mkdir($this->shots, 0775, true);
        @mkdir($this->browsersRoot.'/chromium-'.self::REV, 0775, true);   // pinned-Chromium leg satisfied by default
        $this->hoistedRunner(self::REV);                                   // gate A answers REV by default
        putenv('PLAYWRIGHT_BROWSERS_PATH='.$this->browsersRoot);

        file_put_contents($this->base.'/.gitignore', "/tests/Browser/Screenshots/\n/node_modules/\n/.ms-playwright/\n");
        $this->git('init', '-q');
        $this->commitAll('init');

        $this->designate(false);                 // off by default; each write-path test opts in
        $this->app->setBasePath($this->base);    // the command reads its dirs off base_path()

        // Two DECLARED flows so the declared-flow filter and --flow narrowing have something to key on.
        $this->app->make(FlowCatalog::class)->declare(Bj17TestFlows::class, by: 'splicewire/laravel-beam');
    }

    protected function tearDown(): void
    {
        if (isset($this->base)) {
            $this->designate(false);
            putenv('PLAYWRIGHT_BROWSERS_PATH');
            @chmod($this->baselines, 0775);
            $this->rrmdir($this->base);
        }

        parent::tearDown();
    }

    /**
     * THE red→green test from 17. A declared + entered capture is promoted; an undeclared capture and a
     * non-flow file are ignored. The baseline lands in the baselines directory, apart from the capture.
     */
    public function test_promotes_a_declared_flow_capture_on_the_record_host(): void
    {
        $this->designate(true);
        $this->writeManifest(['readings.offering']);
        $this->writeCapture('readings.offering@1280');  // declared + entered  → promoted
        $this->writeCapture('teams.unknown@1280');      // undeclared          → ignored
        $this->writeCapture('noatsign');                // not a baseline name → ignored

        $this->artisan('splicewire:beam:browser:record-baselines')
            ->expectsOutputToContain('1 baseline(s) promoted')
            ->assertSuccessful();

        $this->assertSame('PNG-readings.offering@1280', file_get_contents($this->baselines.'/readings.offering@1280.png'));
        $this->assertFileDoesNotExist($this->baselines.'/teams.unknown@1280.png');
    }

    /**
     * Done-when 1 (the beam half): clearing the capture directory the way pest-plugin-browser does at the start
     * of a run leaves every committed baseline intact. The steps are the plugin's own
     * (`Pest\Browser\Support\Screenshot::cleanup()`, v4.3.1): unlink every file in `Sliders`, `ImageDiffView` and
     * the capture directory, then rmdir each.
     */
    public function test_the_plugin_clearing_captures_leaves_committed_baselines_intact(): void
    {
        $this->designate(true);
        $this->writeManifest(['readings.offering', 'subscribe.door']);
        $this->writeCapture('readings.offering@1280');
        $this->writeCapture('subscribe.door@1280');

        $this->artisan('splicewire:beam:browser:record-baselines')
            ->expectsOutputToContain('2 baseline(s) promoted')
            ->assertSuccessful();
        $this->commitAll('baselines');

        foreach ([$this->shots.'/Sliders', $this->shots.'/ImageDiffView', $this->shots] as $dir) {
            foreach (glob($dir.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }

        $this->assertDirectoryDoesNotExist($this->shots);
        $this->assertSame('PNG-readings.offering@1280', file_get_contents($this->baselines.'/readings.offering@1280.png'));
        $this->assertSame('PNG-subscribe.door@1280', file_get_contents($this->baselines.'/subscribe.door@1280.png'));
        $this->assertSame('', $this->git('status', '--porcelain'), 'the clear changed nothing git tracks');
    }

    /**
     * Staleness layer 2 (entered-only) AND the declared filter together: a DECLARED-but-not-entered flow
     * and an UNDECLARED flow are both excluded; only the declared + entered capture is promoted.
     */
    public function test_excludes_undeclared_and_unentered_captures(): void
    {
        $this->designate(true);
        $this->writeManifest(['readings.offering']);     // subscribe.door NOT entered
        $this->writeCapture('readings.offering@1280');   // declared + entered       → promoted
        $this->writeCapture('subscribe.door@1280');      // declared, NOT entered    → layer-2 excludes
        $this->writeCapture('teams.unknown@1280');       // undeclared               → excluded

        $this->artisan('splicewire:beam:browser:record-baselines')
            ->expectsOutputToContain('1 baseline(s) promoted')
            ->assertSuccessful();
    }

    /**
     * browser-journeys 35, finding 3: the command prints the run id from the manifest header and each capture's
     * page URL from its `captured` row. A capture with no `captured` row shows as unrecorded, and no URL is
     * refused: the run still reports and exits 0.
     */
    public function test_prints_the_run_id_and_each_capture_page_url(): void
    {
        $this->writeManifest(['readings.offering', 'subscribe.door']);
        $this->appendManifestRows([
            ['run' => '20261203T202500Z-abcd1234', 'started' => '2026-12-03T20:25:00Z'],
            [
                'flow' => 'readings.offering',
                'role' => null,
                'outcome' => FlowOutcome::Captured->value,
                'url' => 'http://127.0.0.1:8123/readings/offering',
                'capture' => 'readings.offering@1280.png',
            ],
        ]);
        $this->writeCapture('readings.offering@1280');
        $this->writeCapture('subscribe.door@1280');   // entered, but its test wrote no captured row

        $this->artisan('splicewire:beam:browser:record-baselines')
            ->expectsOutputToContain('run 20261203T202500Z-abcd1234')
            ->expectsOutputToContain('readings.offering@1280  http://127.0.0.1:8123/readings/offering')
            ->expectsOutputToContain('subscribe.door@1280  (url unrecorded)')
            ->expectsOutputToContain('2 new')
            ->assertSuccessful();
    }

    /** Staleness layer 1: on the record host a missing run manifest fails closed (no silent stale promote). */
    public function test_missing_manifest_fails_closed_on_the_record_host(): void
    {
        $this->designate(true);
        $this->writeCapture('readings.offering@1280');   // no flow-results.jsonl written

        $this->artisan('splicewire:beam:browser:record-baselines')
            ->expectsOutputToContain('No run manifest')
            ->assertFailed();
    }

    /** Staleness layer 3, skip half: a capture older than the run window that matches its baseline is not promoted. */
    public function test_stale_capture_matching_its_baseline_is_skipped_not_promoted(): void
    {
        $this->designate(true);
        $this->writeBaseline('readings.offering@1280', 'PNG-readings.offering@1280');
        $this->commitAll('baseline');
        $this->writeManifest(['readings.offering']);                 // manifest mtime ~ now
        $this->writeCapture('readings.offering@1280');
        touch($this->shots.'/readings.offering@1280.png', time() - (self::RUN_WINDOW_SECONDS * 2)); // predates run

        $this->artisan('splicewire:beam:browser:record-baselines')
            ->expectsOutputToContain('0 baseline(s) promoted')
            ->assertSuccessful();
    }

    /**
     * Staleness layer 3, abort half: a stale capture that DIFFERS from its baseline aborts the whole promote and
     * writes nothing. Unreachable before 35, when capture and baseline were one inode on the record host.
     */
    public function test_stale_capture_that_differs_aborts_the_promote(): void
    {
        $this->designate(true);
        $this->writeBaseline('readings.offering@1280', 'PNG-old');
        $this->commitAll('baseline');
        $this->writeManifest(['readings.offering', 'subscribe.door']);
        $this->writeCapture('readings.offering@1280');
        $this->writeCapture('subscribe.door@1280');
        touch($this->shots.'/readings.offering@1280.png', time() - (self::RUN_WINDOW_SECONDS * 2));

        $this->artisan('splicewire:beam:browser:record-baselines')
            ->expectsOutputToContain('refusing to promote a stale baseline')
            ->assertFailed();

        $this->assertSame('PNG-old', file_get_contents($this->baselines.'/readings.offering@1280.png'));
        $this->assertFileDoesNotExist($this->baselines.'/subscribe.door@1280.png');
    }

    /**
     * Gate leg B (DESIGNATION): the determinism signature is satisfied (fixture Chromium present) but the
     * operator marker is unset → the command refuses to write and reports only, exit 0.
     */
    public function test_without_designation_reports_only_and_never_writes(): void
    {
        $this->designate(false);                         // determinism leg A still satisfied by the fixture
        $this->writeManifest(['readings.offering']);
        $this->writeCapture('readings.offering@1280');

        $this->artisan('splicewire:beam:browser:record-baselines')
            ->expectsOutputToContain('Not the designated record host')
            ->expectsOutputToContain('Drift:')
            ->assertSuccessful();

        $this->assertFileDoesNotExist($this->baselines.'/readings.offering@1280.png');
    }

    /**
     * Gate leg A (pinned Chromium): the marker IS set and the runner answers, but that revision's browser dir is
     * absent → the command refuses to write, names the revision, and reports only, exit 0.
     */
    public function test_without_pinned_chromium_reports_only_and_never_writes(): void
    {
        $this->designate(true);
        @rmdir($this->browsersRoot.'/chromium-'.self::REV);
        $this->writeManifest(['readings.offering']);
        $this->writeCapture('readings.offering@1280');

        // One write carries both the refusal and the reason, and PendingCommand ticks off only one substring
        // per write, so the reason alone is asserted; the file assertion below proves nothing was written.
        $this->artisan('splicewire:beam:browser:record-baselines')
            ->expectsOutputToContain('chromium-'.self::REV.' is not installed')
            ->assertSuccessful();

        $this->assertFileDoesNotExist($this->baselines.'/readings.offering@1280.png');
    }

    /** `--flow` narrows promotion to the named key even when several declared+entered captures are present. */
    public function test_flow_option_narrows_promotion(): void
    {
        $this->designate(true);
        $this->writeManifest(['readings.offering', 'subscribe.door']);
        $this->writeCapture('readings.offering@1280');
        $this->writeCapture('subscribe.door@1280');

        $this->artisan('splicewire:beam:browser:record-baselines', ['--flow' => ['readings.offering']])
            ->expectsOutputToContain('1 baseline(s) promoted')
            ->assertSuccessful();
    }

    /** `--check` never writes, even on the record host. A capture with no baseline yet is `new`, exit 0. */
    public function test_check_reports_a_new_capture_without_writing_on_the_record_host(): void
    {
        $this->designate(true);
        $this->writeManifest(['readings.offering']);
        $this->writeCapture('readings.offering@1280');

        $this->artisan('splicewire:beam:browser:record-baselines', ['--check' => true])
            ->expectsOutputToContain('1 new')
            ->assertSuccessful();

        $this->assertFileDoesNotExist($this->baselines.'/readings.offering@1280.png');
    }

    /** Appearance drift off the record host is informational: a changed baseline still exits 0. */
    public function test_changed_baseline_off_the_record_host_exits_zero(): void
    {
        $this->writeBaseline('readings.offering@1280', 'PNG-old');
        $this->commitAll('baseline');
        $this->writeManifest(['readings.offering']);
        $this->writeCapture('readings.offering@1280');

        $this->artisan('splicewire:beam:browser:record-baselines')
            ->expectsOutputToContain('1 changed')
            ->assertSuccessful();
    }

    /** A failed copy into the (distinct) baseline dir is not reported as promoted and exits non-zero. */
    public function test_copy_failure_is_not_promoted_and_exits_nonzero(): void
    {
        $this->designate(true);
        $this->writeManifest(['readings.offering']);
        $this->writeCapture('readings.offering@1280');

        @mkdir($this->baselines, 0775, true);
        chmod($this->baselines, 0500);

        $this->artisan('splicewire:beam:browser:record-baselines')
            ->doesntExpectOutputToContain('1 baseline(s) promoted')
            ->expectsOutputToContain('could not be written')
            ->assertFailed();
    }

    /**
     * A baseline FILE that is the capture file (same device + inode: here a hard link, as a case-fold would make)
     * is refused at the copy and never counted as promoted.
     */
    public function test_a_baseline_that_is_the_capture_file_fails_closed(): void
    {
        $this->designate(true);
        $this->writeManifest(['readings.offering']);
        $this->writeCapture('readings.offering@1280');
        @mkdir($this->baselines, 0775, true);
        link($this->shots.'/readings.offering@1280.png', $this->baselines.'/readings.offering@1280.png');

        $this->artisan('splicewire:beam:browser:record-baselines')
            ->doesntExpectOutputToContain('1 baseline(s) promoted')
            ->expectsOutputToContain('could not be written')
            ->assertFailed();
    }

    /** A symlinked baseline directory (here onto the capture dir) is refused by name before anything is read. */
    public function test_a_symlinked_baseline_directory_is_refused_by_name(): void
    {
        $this->designate(true);
        $this->writeManifest(['readings.offering']);
        $this->writeCapture('readings.offering@1280');
        symlink($this->shots, $this->baselines);

        $this->artisan('splicewire:beam:browser:record-baselines')
            ->expectsOutputToContain('is a symbolic link')
            ->assertFailed();
    }

    // ---- browser-journeys 35: the repo checks --------------------------------------------------

    /** The legacy guard: a repo that still tracks a PNG under the old name exits 1 and names the `git mv`. */
    public function test_a_repo_tracking_the_old_baseline_dir_exits_one_naming_the_git_mv(): void
    {
        @mkdir($this->base.'/tests/Browser/screenshots', 0775, true);
        file_put_contents($this->base.'/tests/Browser/screenshots/readings.offering@1280.png', 'PNG-old');
        $this->git('add', '-f', 'tests/Browser/screenshots/readings.offering@1280.png');
        $this->git('commit', '-q', '--no-verify', '-m', 'legacy');
        $this->writeManifest(['readings.offering']);
        $this->writeCapture('readings.offering@1280');

        // Review M1: the remedy restores, then moves each tracked file. A directory git mv drags untracked captures
        // along on a case-insensitive volume, fails after the plugin's clear, and nests into an existing baselines/.
        // (One substring per write: the whole remedy is one error line.)
        $this->artisan('splicewire:beam:browser:record-baselines', ['--check' => true])
            ->expectsOutputToContain('git restore --worktree -- tests/Browser/screenshots')
            ->doesntExpectOutputToContain('git mv tests/Browser/screenshots tests/Browser/baselines')
            ->assertFailed();
    }

    public function test_pngs_tracked_under_the_capture_dir_are_named_as_committed_captures(): void
    {
        // Review N1: the guard also matches the capture directory. Name the directory found, and do not advise
        // moving captures into baselines.
        file_put_contents($this->shots.'/readings.offering@1280.png', 'PNG-captured');
        $this->git('add', '-f', 'tests/Browser/Screenshots/readings.offering@1280.png');
        $this->git('commit', '-q', '--no-verify', '-m', 'committed capture');
        $this->writeManifest(['readings.offering']);

        $this->artisan('splicewire:beam:browser:record-baselines', ['--check' => true])
            ->expectsOutputToContain('under tests/Browser/Screenshots, the capture directory')
            ->doesntExpectOutputToContain('git restore --worktree')
            ->assertFailed();
    }

    public function test_a_symlinked_parent_of_the_baseline_directory_is_refused_by_name(): void
    {
        // Review N2: a symlinked tests/Browser breaks git's ignore probe the same way a symlinked baselines/ does.
        $real = $this->base.'/elsewhere/Browser';
        @mkdir(dirname($real), 0775, true);
        rename($this->base.'/tests/Browser', $real);
        symlink($real, $this->base.'/tests/Browser');
        $this->designate(true);
        $this->writeManifest(['readings.offering']);
        $this->writeCapture('readings.offering@1280');

        // Laravel's console components print paths under base_path() relative to it, so the link is named
        // "tests/Browser" here (with --into it would be the absolute path).
        $this->artisan('splicewire:beam:browser:record-baselines')
            ->expectsOutputToContain('tests/Browser is a symbolic link')
            ->assertFailed();
    }

    public function test_off_the_record_host_with_no_captures_still_names_the_gate_reason(): void
    {
        // Review N3: the zero-capture return used to come before the only line that printed the gate's reason.
        $this->writeManifest([]);

        $this->artisan('splicewire:beam:browser:record-baselines')
            ->expectsOutputToContain('Not the designated record host')
            ->assertSuccessful();
    }

    /** Tracked-missing, unstaged: a baseline committed at HEAD and deleted from the work tree exits 1 under --check. */
    public function test_a_deleted_committed_baseline_exits_one_under_check(): void
    {
        $this->writeBaseline('readings.offering@1280', 'PNG-readings.offering@1280');
        $this->commitAll('baseline');
        unlink($this->baselines.'/readings.offering@1280.png');
        $this->writeManifest(['subscribe.door']);
        $this->writeCapture('subscribe.door@1280');

        $this->artisan('splicewire:beam:browser:record-baselines', ['--check' => true])
            ->expectsOutputToContain('tests/Browser/baselines/readings.offering@1280.png')
            ->assertFailed();
    }

    /** Tracked-missing, staged: a deletion already in the index is caught too, on the write path. */
    public function test_a_staged_deletion_of_a_committed_baseline_exits_one_on_the_write_path(): void
    {
        $this->designate(true);
        $this->writeBaseline('readings.offering@1280', 'PNG-readings.offering@1280');
        $this->commitAll('baseline');
        $this->git('rm', '-q', 'tests/Browser/baselines/readings.offering@1280.png');
        $this->writeManifest(['subscribe.door']);
        $this->writeCapture('subscribe.door@1280');

        $this->artisan('splicewire:beam:browser:record-baselines')
            ->expectsOutputToContain('deleted from the work tree')
            ->assertFailed();

        $this->assertFileDoesNotExist($this->baselines.'/subscribe.door@1280.png');
    }

    /** When git cannot be asked (the app is not a work tree), the command exits 1 and says the check did not run. */
    public function test_a_repo_git_cannot_read_exits_one(): void
    {
        $this->rrmdir($this->base.'/.git');
        $this->writeManifest(['readings.offering']);
        $this->writeCapture('readings.offering@1280');

        $this->artisan('splicewire:beam:browser:record-baselines', ['--check' => true])
            ->expectsOutputToContain('did not run')
            ->assertFailed();
    }

    /** A repo with no commit has nothing to compare: it passes, with a line saying so. */
    public function test_a_repo_with_no_commit_passes_with_a_line(): void
    {
        $this->rrmdir($this->base.'/.git');
        $this->git('init', '-q');
        $this->writeManifest(['readings.offering']);
        $this->writeCapture('readings.offering@1280');

        $this->artisan('splicewire:beam:browser:record-baselines', ['--check' => true])
            ->expectsOutputToContain('has no commit yet')
            ->assertSuccessful();
    }

    /** The write path refuses when the app repo does not ignore the capture directory. */
    public function test_an_unignored_capture_dir_refuses_on_the_write_path(): void
    {
        $this->designate(true);
        file_put_contents($this->base.'/.gitignore', "/node_modules/\n/.ms-playwright/\n");
        $this->writeManifest(['readings.offering']);
        $this->writeCapture('readings.offering@1280');

        $this->artisan('splicewire:beam:browser:record-baselines')
            ->expectsOutputToContain('does not ignore tests/Browser/Screenshots')
            ->assertFailed();

        $this->assertFileDoesNotExist($this->baselines.'/readings.offering@1280.png');
    }

    /** `--check` only warns on an unignored capture directory, so a developer's Mac still gets its report. */
    public function test_an_unignored_capture_dir_warns_under_check(): void
    {
        file_put_contents($this->base.'/.gitignore', "/node_modules/\n/.ms-playwright/\n");
        $this->writeManifest(['readings.offering']);
        $this->writeCapture('readings.offering@1280');

        $this->artisan('splicewire:beam:browser:record-baselines', ['--check' => true])
            ->expectsOutputToContain('does not ignore tests/Browser/Screenshots')
            ->expectsOutputToContain('Drift:')
            ->assertSuccessful();
    }

    /** An ignored baseline directory exits 1 under `--check` too: no baseline written there could be committed. */
    public function test_an_ignored_baseline_dir_exits_one_under_check(): void
    {
        file_put_contents($this->base.'/.gitignore', "/tests/Browser/Screenshots/\n/tests/Browser/baselines/\n", FILE_APPEND);
        $this->writeManifest(['readings.offering']);
        $this->writeCapture('readings.offering@1280');

        $this->artisan('splicewire:beam:browser:record-baselines', ['--check' => true])
            ->expectsOutputToContain('ignores tests/Browser/baselines')
            ->assertFailed();
    }

    // ---- browser-journeys 35: gate A asks the runner --------------------------------------------

    /**
     * A pnpm isolated install: `.bin/playwright` is a shell shim running `@playwright/test/cli.js`, and each
     * package is a symlink into `.pnpm`. There is no top-level `playwright-core`, so the fixed paths gate A used
     * to read do not exist. The runner names REV, and its own code never runs.
     */
    public function test_gate_a_reads_the_revision_from_a_pnpm_layout(): void
    {
        $this->resetRunner();
        $this->pnpmRunner(self::REV);

        $this->assertGateAnswers('chromium-'.self::REV.' is not installed');
        $this->assertRunnerCodeNeverRan();
    }

    /** A hoisted layout: `.bin/playwright` is a symlink to `playwright/cli.js`. */
    public function test_gate_a_reads_the_revision_from_a_hoisted_layout(): void
    {
        $this->assertGateAnswers('chromium-'.self::REV.' is not installed');
        $this->assertRunnerCodeNeverRan();
    }

    /**
     * The pnpm layout plus an unrelated top-level `node_modules/playwright-core` naming another revision (9999).
     * Resolving `playwright-core` straight from `@playwright/test` would find it; following the declared chain
     * finds the runner's own. The gate must report REV.
     */
    public function test_gate_a_reports_the_runners_revision_not_a_stale_top_level_copy(): void
    {
        $this->resetRunner();
        $this->pnpmRunner(self::REV);
        $this->package($this->base.'/node_modules/playwright-core', 'playwright-core');
        $this->browsersJson($this->base.'/node_modules/playwright-core', '9999');

        $this->assertGateAnswers('chromium-'.self::REV.' is not installed');
    }

    /** Fails closed when `.bin/playwright` is missing. */
    public function test_gate_a_runner_missing(): void
    {
        unlink($this->base.'/node_modules/.bin/playwright');

        $this->assertGateAnswers('no lock-pinned Chromium: runner-missing');
    }

    /** Fails closed when the runner's `node` cannot start. */
    public function test_gate_a_node_unavailable(): void
    {
        $this->resetRunner();
        $this->shim('exec /nonexistent/bj35/node "$basedir/../playwright/cli.js" "$@"');

        $this->assertGateAnswers('no lock-pinned Chromium: node-unavailable');
    }

    /** Fails closed when the runner's package is neither `@playwright/test` nor `playwright`. */
    public function test_gate_a_runner_unrecognized(): void
    {
        $this->resetRunner();
        $dir = $this->base.'/node_modules/some-other-runner';
        $this->package($dir, 'some-other-runner');
        $this->cli($dir);
        $this->shim('exec node "$basedir/../some-other-runner/cli.js" "$@"');

        $this->assertGateAnswers('no lock-pinned Chromium: runner-unrecognized');
    }

    /** Fails closed when the chain to `playwright-core` does not resolve. */
    public function test_gate_a_chain_unresolved(): void
    {
        $this->rrmdir($this->base.'/node_modules/playwright-core');

        $this->assertGateAnswers('no lock-pinned Chromium: chain-unresolved');
    }

    /** Fails closed when `browsers.json` is unreadable. */
    public function test_gate_a_browsers_json_unreadable(): void
    {
        unlink($this->base.'/node_modules/playwright-core/browsers.json');

        $this->assertGateAnswers('no lock-pinned Chromium: browsers-json-unreadable');
    }

    /** The preload beam ships exists where the command passes it. */
    public function test_the_preload_ships_with_beam(): void
    {
        $this->assertFileExists(RecordBrowserBaselinesCommand::probePreload());
    }

    // ---- browser-journeys 25: registrant filter (--for) + target repo (--into) ------------------

    /**
     * `--for=<package>` keeps ONLY flows that package declared; a declared flow owned by ANOTHER package
     * is listed as skipped and never written. `--into=<repo>` writes the committed baseline into that
     * repo's tree, not the running app base path.
     */
    public function test_for_filters_to_the_named_registrants_flows_and_into_writes_that_repo(): void
    {
        $this->designate(true);
        $this->app->make(FlowCatalog::class)->declare(Bj25AccountsFlows::class, by: 'splicewire/beam-accounts');

        $into = $this->base.'/accounts-repo';
        @mkdir($into, 0775, true);

        $this->writeManifest(['readings.offering', 'account.security']);
        $this->writeCapture('readings.offering@1280');   // splicewire/laravel-beam → skipped by --for
        $this->writeCapture('account.security@1280');    // splicewire/beam-accounts → promoted into $into

        $this->artisan('splicewire:beam:browser:record-baselines', [
            '--for' => 'splicewire/beam-accounts',
            '--into' => $into,
        ])
            ->expectsOutputToContain('skipped (not declared by splicewire/beam-accounts')
            ->expectsOutputToContain('1 baseline(s) promoted')
            ->assertSuccessful();

        $this->assertSame(
            'PNG-account.security@1280',
            file_get_contents($into.'/tests/Browser/baselines/account.security@1280.png'),
        );
        $this->assertFileDoesNotExist($into.'/tests/Browser/baselines/readings.offering@1280.png');
    }

    /**
     * A flow key DECLARED BY BOTH packages SUPERSEDES: the LATER registrant wins, so the baseline is
     * committed ONLY into the winning package's repo, never duplicated into the superseded one. Registration
     * order is pinned here by declare() call sequence: commerce declares `shared.widget` LAST and wins.
     */
    public function test_a_superseded_flow_is_committed_only_into_the_winning_package_repo(): void
    {
        $this->designate(true);
        $catalog = $this->app->make(FlowCatalog::class);
        $catalog->declare(Bj25AccountsFlows::class, by: 'splicewire/beam-accounts');   // FIRST → superseded
        $catalog->declare(Bj25CommerceFlows::class, by: 'splicewire/beam-commerce');   // LAST  → winner

        $accountsRepo = $this->base.'/accounts-repo';
        $commerceRepo = $this->base.'/commerce-repo';
        @mkdir($accountsRepo, 0775, true);
        @mkdir($commerceRepo, 0775, true);

        $this->writeManifest(['account.security', 'commerce.cart', 'shared.widget']);
        $this->writeCapture('account.security@1280');
        $this->writeCapture('commerce.cart@1280');
        $this->writeCapture('shared.widget@1280');

        $this->artisan('splicewire:beam:browser:record-baselines', [
            '--for' => 'splicewire/beam-accounts',
            '--into' => $accountsRepo,
        ])
            ->expectsOutputToContain('skipped (not declared by splicewire/beam-accounts')
            ->expectsOutputToContain('1 baseline(s) promoted')
            ->assertSuccessful();

        $this->artisan('splicewire:beam:browser:record-baselines', [
            '--for' => 'splicewire/beam-commerce',
            '--into' => $commerceRepo,
        ])
            ->expectsOutputToContain('2 baseline(s) promoted')
            ->assertSuccessful();

        $this->assertFileExists($commerceRepo.'/tests/Browser/baselines/shared.widget@1280.png');
        $this->assertFileDoesNotExist($accountsRepo.'/tests/Browser/baselines/shared.widget@1280.png');
        $this->assertFileExists($accountsRepo.'/tests/Browser/baselines/account.security@1280.png');
        $this->assertFileExists($commerceRepo.'/tests/Browser/baselines/commerce.cart@1280.png');
        $this->assertFileDoesNotExist($accountsRepo.'/tests/Browser/baselines/commerce.cart@1280.png');
        $this->assertFileDoesNotExist($commerceRepo.'/tests/Browser/baselines/account.security@1280.png');
    }

    /** `--into` without `--for` fails closed — a target repo must name whose flows it receives. */
    public function test_into_without_for_fails_closed(): void
    {
        $this->designate(true);
        $into = $this->base.'/some-repo';
        @mkdir($into, 0775, true);
        $this->writeManifest(['readings.offering']);
        $this->writeCapture('readings.offering@1280');

        $this->artisan('splicewire:beam:browser:record-baselines', ['--into' => $into])
            ->expectsOutputToContain('--into names a target repo but --for')
            ->assertFailed();

        $this->assertFileDoesNotExist($into.'/tests/Browser/baselines/readings.offering@1280.png');
    }

    /** `--into` naming a path that is not an existing directory fails closed — a typo creates no stray tree. */
    public function test_into_missing_directory_fails_closed(): void
    {
        $this->designate(true);
        $this->writeManifest(['readings.offering']);
        $this->writeCapture('readings.offering@1280');

        $this->artisan('splicewire:beam:browser:record-baselines', [
            '--for' => 'splicewire/laravel-beam',
            '--into' => $this->base.'/no-such-repo',
        ])
            ->expectsOutputToContain('is not an existing directory')
            ->assertFailed();

        $this->assertDirectoryDoesNotExist($this->base.'/no-such-repo');
    }

    /** `--for` naming a package that declares no flow in this catalog fails closed — never a silent empty success. */
    public function test_for_unknown_package_fails_closed(): void
    {
        $this->designate(true);
        $this->writeManifest(['readings.offering']);
        $this->writeCapture('readings.offering@1280');

        $this->artisan('splicewire:beam:browser:record-baselines', ['--for' => 'splicewire/not-installed'])
            ->expectsOutputToContain('declares no flow')
            ->assertFailed();
    }

    /** Off the record host a `--for`/`--into` package run still writes NOTHING — it reports drift only, exit 0. */
    public function test_for_into_off_record_host_writes_nothing(): void
    {
        $this->designate(false);
        $this->app->make(FlowCatalog::class)->declare(Bj25AccountsFlows::class, by: 'splicewire/beam-accounts');

        $into = $this->base.'/accounts-repo';
        @mkdir($into, 0775, true);
        $this->writeManifest(['account.security']);
        $this->writeCapture('account.security@1280');

        $this->artisan('splicewire:beam:browser:record-baselines', [
            '--for' => 'splicewire/beam-accounts',
            '--into' => $into,
        ])
            ->expectsOutputToContain('Not the designated record host')
            ->assertSuccessful();

        $this->assertFileDoesNotExist($into.'/tests/Browser/baselines/account.security@1280.png');
    }

    // ---- fixtures -------------------------------------------------------------------------------

    /**
     * Run the command designated but without the revision's browser dir, so the off-host message carries gate
     * A's answer: the revision it read, or the reason it could not.
     */
    private function assertGateAnswers(string $expected): void
    {
        $this->designate(true);
        @rmdir($this->browsersRoot.'/chromium-'.self::REV);
        $this->writeManifest(['readings.offering']);
        $this->writeCapture('readings.offering@1280');

        $this->artisan('splicewire:beam:browser:record-baselines')
            ->expectsOutputToContain($expected)
            ->assertSuccessful();

        $this->assertFileDoesNotExist($this->baselines.'/readings.offering@1280.png');
    }

    private function assertRunnerCodeNeverRan(): void
    {
        $ran = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
            $this->base.'/node_modules',
            \FilesystemIterator::SKIP_DOTS,
        ));

        foreach ($it as $file) {
            if ($file->getFilename() === 'RAN') {
                $ran[] = $file->getPathname();
            }
        }

        $this->assertSame([], $ran, "the runner's own code ran");
    }

    /** A hoisted layout: `playwright` + `playwright-core` at the top, `.bin/playwright` a symlink to the cli. */
    private function hoistedRunner(string $revision): void
    {
        $nm = $this->base.'/node_modules';
        $this->package($nm.'/playwright', 'playwright');
        $this->cli($nm.'/playwright');
        $this->package($nm.'/playwright-core', 'playwright-core');
        $this->browsersJson($nm.'/playwright-core', $revision);
        @mkdir($nm.'/.bin', 0775, true);
        symlink('../playwright/cli.js', $nm.'/.bin/playwright');
    }

    /** A pnpm isolated layout: packages in `.pnpm`, linked by symlinks; `.bin/playwright` a shell shim. */
    private function pnpmRunner(string $revision): void
    {
        $nm = $this->base.'/node_modules';
        $store = $nm.'/.pnpm';
        $test = $store.'/@playwright+test@1.61.1/node_modules/@playwright/test';
        $pw = $store.'/playwright@1.61.1/node_modules/playwright';
        $core = $store.'/playwright-core@1.61.1/node_modules/playwright-core';

        $this->package($test, '@playwright/test');
        $this->cli($test);
        $this->package($pw, 'playwright');
        $this->cli($pw);
        $this->package($core, 'playwright-core');
        $this->browsersJson($core, $revision);

        symlink('../../playwright@1.61.1/node_modules/playwright', $store.'/@playwright+test@1.61.1/node_modules/playwright');
        symlink('../../playwright-core@1.61.1/node_modules/playwright-core', $store.'/playwright@1.61.1/node_modules/playwright-core');
        @mkdir($nm.'/@playwright', 0775, true);
        symlink('../.pnpm/@playwright+test@1.61.1/node_modules/@playwright/test', $nm.'/@playwright/test');

        $this->shim('exec node "$basedir/../@playwright/test/cli.js" "$@"');
    }

    private function resetRunner(): void
    {
        $this->rrmdir($this->base.'/node_modules');
    }

    /** `.bin/playwright` as a shell shim (pnpm's shape) whose last line is `$exec`. */
    private function shim(string $exec): void
    {
        $bin = $this->base.'/node_modules/.bin';
        @mkdir($bin, 0775, true);
        file_put_contents($bin.'/playwright', "#!/bin/sh\nbasedir=\$(dirname \"\$0\")\n{$exec}\n");
        chmod($bin.'/playwright', 0755);
    }

    private function package(string $dir, string $name): void
    {
        @mkdir($dir, 0775, true);
        file_put_contents($dir.'/package.json', (string) json_encode([
            'name' => $name,
            'exports' => ['./package.json' => './package.json'],
        ]));
    }

    /** A stand-in runner script: if it ever runs it leaves a RAN file and exits 3. */
    private function cli(string $dir): void
    {
        file_put_contents(
            $dir.'/cli.js',
            "#!/usr/bin/env node\nrequire('fs').writeFileSync(__dirname + '/RAN', '1');\nprocess.exit(3);\n",
        );
        chmod($dir.'/cli.js', 0755);
    }

    private function browsersJson(string $dir, string $revision): void
    {
        file_put_contents($dir.'/browsers.json', (string) json_encode([
            'browsers' => [['name' => 'chromium', 'revision' => $revision]],
        ]));
    }

    private function designate(bool $on): void
    {
        if ($on) {
            $_SERVER[self::MARKER] = '1';
            $_ENV[self::MARKER] = '1';
            putenv(self::MARKER.'=1');
        } else {
            unset($_SERVER[self::MARKER], $_ENV[self::MARKER]);
            putenv(self::MARKER);
        }

        config()->set('beam.core.screenshot_record_host', $on);
    }

    /** @param  list<string>  $flows  flow keys (role null) the manifest records as ENTERED. */
    private function writeManifest(array $flows): void
    {
        @mkdir($this->shots, 0775, true);
        $lines = array_map(
            static fn (string $flow): string => (string) json_encode([
                'flow' => $flow,
                'role' => null,
                'outcome' => FlowOutcome::Entered->value,
            ]),
            $flows,
        );

        file_put_contents($this->shots.'/flow-results.jsonl', implode("\n", $lines)."\n");
    }

    /** @param  list<array<string, mixed>>  $rows  raw manifest rows (a run header, captured rows) appended as written */
    private function appendManifestRows(array $rows): void
    {
        foreach ($rows as $row) {
            file_put_contents($this->shots.'/flow-results.jsonl', json_encode($row, JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND);
        }
    }

    private function writeCapture(string $name): void
    {
        @mkdir($this->shots, 0775, true);
        file_put_contents($this->shots.'/'.$name.'.png', 'PNG-'.$name);
    }

    private function writeBaseline(string $name, string $bytes): void
    {
        @mkdir($this->baselines, 0775, true);
        file_put_contents($this->baselines.'/'.$name.'.png', $bytes);
    }

    private function commitAll(string $message): void
    {
        $this->git('add', '-A');
        $this->git('commit', '-q', '--no-verify', '--allow-empty', '-m', $message);
    }

    /** git in the fixture repo, with a throwaway identity passed per call (never a global config write). */
    private function git(string ...$args): string
    {
        $command = 'git -C '.escapeshellarg($this->base)
            .' -c user.name=beam-test -c user.email=beam-test@example.invalid -c commit.gpgsign=false '
            .implode(' ', array_map('escapeshellarg', $args)).' 2>&1';

        exec($command, $output, $code);

        if ($code !== 0) {
            $this->fail("fixture git failed ({$code}): {$command}\n".implode("\n", $output));
        }

        return implode("\n", $output);
    }

    private function rrmdir(string $dir): void
    {
        if (is_link($dir)) {
            @unlink($dir);

            return;
        }

        if (! is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir.'/'.$entry;
            is_dir($path) && ! is_link($path) ? $this->rrmdir($path) : @unlink($path);
        }

        @rmdir($dir);
    }
}

/** Two declared flows for the catalog membership + --flow narrowing exercises (both dotted, guest, no routes). */
final class Bj17TestFlows implements DeclaresFlows
{
    public static function flows(): array
    {
        return [
            new FlowDeclaration(
                key: 'readings.offering',
                label: 'Readings offering',
                routes: [],
                gate: AlwaysOn::class,
                checkpoint: null,
                roles: [],
            ),
            new FlowDeclaration(
                key: 'subscribe.door',
                label: 'Subscribe door',
                routes: [],
                gate: AlwaysOn::class,
                checkpoint: null,
                roles: [],
            ),
        ];
    }
}

/**
 * browser-journeys 25: a SECOND package's flows. One exclusive to it (`account.security`) and one
 * (`shared.widget`) also declared by {@see Bj25CommerceFlows}, the co-declared key that supersedes.
 */
final class Bj25AccountsFlows implements DeclaresFlows
{
    public static function flows(): array
    {
        return [
            new FlowDeclaration(
                key: 'account.security',
                label: 'Account security',
                routes: [],
                gate: AlwaysOn::class,
                checkpoint: null,
                roles: [],
            ),
            new FlowDeclaration(
                key: 'shared.widget',
                label: 'Shared widget',
                routes: [],
                gate: AlwaysOn::class,
                checkpoint: null,
                roles: [],
            ),
        ];
    }
}

/**
 * browser-journeys 25: a THIRD package's flows. One exclusive (`commerce.cart`) and the same
 * `shared.widget` {@see Bj25AccountsFlows} declares.
 */
final class Bj25CommerceFlows implements DeclaresFlows
{
    public static function flows(): array
    {
        return [
            new FlowDeclaration(
                key: 'commerce.cart',
                label: 'Commerce cart',
                routes: [],
                gate: AlwaysOn::class,
                checkpoint: null,
                roles: [],
            ),
            new FlowDeclaration(
                key: 'shared.widget',
                label: 'Shared widget',
                routes: [],
                gate: AlwaysOn::class,
                checkpoint: null,
                roles: [],
            ),
        ];
    }
}
