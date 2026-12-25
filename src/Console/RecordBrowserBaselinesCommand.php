<?php

namespace Splicewire\Beam\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Rushing\Popcorn\Registries\IsRegistry;
use Splicewire\Beam\Flows\FlowCatalog;
use Splicewire\Beam\Testing\Flow;
use Splicewire\Beam\Testing\FlowOutcome;

/**
 * `php artisan splicewire:beam:browser:record-baselines` — promote the browser suite's fresh captures
 * into the COMMITTED screenshot baselines (browser-journeys 17). This command is the ONLY writer under
 * `tests/Browser/baselines`; a browser test only ever COMPARES against those baselines and writes its own
 * capture to the gitignored `tests/Browser/Screenshots`. See
 * {@see \Splicewire\Beam\Testing\FlowScreenshot} and {@see \Splicewire\Beam\Testing\FlowRun}.
 *
 * PROMOTE-ONLY, two-step. This command does NOT drive the browser — pest-plugin-browser (browser-journeys
 * 10/11) owns capture. The operator runs the Browser suite FIRST (it writes the captures and the run
 * manifest `flow-results.jsonl`), THEN runs this command to promote those captures. Driving the browser
 * here would duplicate the suite and couple recording to one runner.
 *
 * TWO DIRECTORIES (browser-journeys 35):
 *   - `tests/Browser/baselines/<key>[--<role>]@<width>.png`  — committed baseline (this command writes it).
 *   - `tests/Browser/Screenshots/<same>.png`                 — gitignored fresh capture (the test writes it).
 * The names differ by more than case. They used to be `screenshots` and `Screenshots`, which fold to one
 * directory on a case-insensitive volume (the record host's), and pest-plugin-browser empties its capture
 * directory at the start of every run, so an ordinary suite run deleted the tracked baselines. Before it reads
 * captures the command refuses a repo that still tracks PNGs under the old name, a baseline deleted against
 * HEAD, a capture directory git does not ignore, and a baseline directory git does ignore.
 *
 * RECORD-HOST GATE (done-when 4 + 5 — "a stray run on another Mac cannot overwrite baselines"):
 * writing a baseline requires BOTH
 *   (A) the determinism signature — {Darwin, arm64} + the lock-pinned Chromium — so a baseline is only
 *       ever written where captures are byte-deterministic; AND
 *   (B) the single-host DESIGNATION — the operator-set `BEAM_SCREENSHOT_RECORD_HOST` marker, present on
 *       exactly one canonical host (tots). (A) alone is necessary-not-sufficient: the fleet runs several
 *       arch-identical Macs with the same pinned Chromium, and two of them both writing would corrupt the
 *       byte-exact baselines. A host that fails EITHER gate does not write: it reports the drift it sees
 *       and exits 0 (an off-host run is informational, never a failure). The marker is documented for the
 *       operator in the ticket-19 runbook so the gate is never a silent refusal.
 *
 * STALENESS GUARD (a stale promote silently commits an OLD baseline — the thing this must not do):
 *   1. the run manifest `flow-results.jsonl` MUST exist — absent = no evidence the Browser suite ran, so
 *      the write path REFUSES (fail-closed) and tells the operator to run the suite first;
 *   2. only a capture whose `flow`+`role` has an `entered` manifest row is promoted — a `skipped-deviation`
 *      flow produced no real capture, and a stray PNG with no row is never promoted;
 *   3. a capture older than the latest run (its mtime predates the manifest beyond {@see RUN_WINDOW_SECONDS})
 *      that ALSO differs from its committed baseline aborts the whole promote — re-run the suite, never
 *      commit a leftover. (Layer 3 uses an mtime window. Since browser-journeys 35 the manifest opens with a
 *      run-id header row, and the command prints that id; making it the hard boundary is ticket 17's
 *      follow-up.)
 */
class RecordBrowserBaselinesCommand extends Command
{
    /** The operator-set marker naming the one canonical record host (tots). Provisioned per the 19 runbook. */
    private const RECORD_HOST_MARKER = 'BEAM_SCREENSHOT_RECORD_HOST';

    /**
     * How far before the manifest's last write a capture may still count as "this run" (seconds). A Browser
     * suite run is bounded well under this; a capture older than it is a leftover from an earlier run. This
     * window is the stopgap until the run-id header `flow-results.jsonl` now carries is used as the boundary
     * (ticket 17 follow-up).
     */
    private const RUN_WINDOW_SECONDS = 3600;

    /** Where pest-plugin-browser writes captures. The plugin hardcodes it and empties it at each run's start. */
    private const CAPTURE_DIR = 'tests/Browser/Screenshots';

    /** Where the committed baselines live (browser-journeys 35). Never a case-fold of {@see CAPTURE_DIR}. */
    private const BASELINE_DIR = 'tests/Browser/baselines';

    /** The pre-35 baseline directory. A repo that still tracks PNGs here must `git mv` them first. */
    private const LEGACY_BASELINE_DIRS = ['tests/Browser/screenshots', 'tests/Browser/Screenshots'];

    /** Seconds gate A gives the browser runner to print its Chromium revision. A timeout is `node-unavailable`. */
    private const PROBE_TIMEOUT_SECONDS = 20;

    /** The line key the preload prints its answer under. */
    private const PROBE_KEY = 'beam_chromium_probe';

    /** @var array{revision: ?string, reason: ?string}|null  gate A's answer, asked once per run */
    private ?array $chromiumProbe = null;

    protected $signature = 'splicewire:beam:browser:record-baselines
        {--flow=* : Limit to these flow keys (default: every declared flow with a fresh capture).}
        {--for= : Keep only flows whose catalog registrant is this package (a composer name, e.g. splicewire/beam-accounts). A PACKAGE reference run; default (unset) commits every declared flow — the host pass. A key two packages both declare is kept for EACH, so it is committed into both their repos, never guessed.}
        {--into= : Write the committed baselines into THIS repo root (its tests/Browser/baselines) instead of the running app base path; fresh captures are still read from the app base path. Requires --for. Default (unset) writes under the running app — the host pass.}
        {--check : Never write; report what WOULD change and exit 0. This is also forced off the record host.}';

    protected $description = 'Promote the browser suite\'s fresh captures into the committed screenshot baselines (record host only).';

    public function handle(FlowCatalog $catalog): int
    {
        // The fresh captures are ALWAYS read from the running app's base path — the Browser suite ran
        // here and wrote them. Only the committed-baseline DESTINATION (and the git repo its drift is
        // reported in) moves with --into; a package reference run reads the host's captures and writes
        // the package's own repo.
        $captureDir = base_path(self::CAPTURE_DIR);   // gitignored; the test writes here

        // Resolve the target repo + registrant filter from --into/--for. Fail-closed: a mistyped package
        // or a missing target repo refuses rather than silently writing the wrong (or no) baselines.
        $target = $this->resolveTarget($catalog);

        if (is_int($target)) {
            return $target; // a guard already reported why and chose the exit code
        }

        [$baselineDir, $gitRoot, $allowedKeys] = $target;

        $writing = ! $this->option('check') && $this->isRecordHost();

        // The repo checks run in both modes, before any capture is read: each one names a state in which a
        // report would mislead and a write would do damage.
        if (! $this->repoIsSound($gitRoot, $writing)) {
            return self::FAILURE;
        }

        $manifest = $this->readManifest($captureDir);

        if ($manifest === null && $writing) {
            $this->components->error(
                "No run manifest at {$captureDir}/flow-results.jsonl — no evidence the Browser suite ran. "
                .'Run the Browser suite first; this command only promotes a fresh run\'s captures.'
            );

            return self::FAILURE;
        }

        $registrantSkipped = [];
        $captures = $this->gatherCaptures($captureDir, $catalog, $manifest, $allowedKeys, $registrantSkipped);

        $forOption = $this->option('for');
        $declaredBy = is_string($forOption) ? $forOption : '';

        if ($registrantSkipped !== []) {
            $this->components->info(
                count($registrantSkipped).' capture(s) skipped (not declared by '.$declaredBy.', not written): '
                .implode(', ', $registrantSkipped)
            );
        }

        if ($captures === []) {
            $this->warnIfNotRecordHost();

            if ($allowedKeys !== null && $registrantSkipped !== []) {
                $this->components->warn(
                    'No promotable captures declared by '.$declaredBy.' in this run — nothing to record for that package.'
                );

                return self::SUCCESS;
            }

            $this->components->warn(
                "No promotable captures under {$captureDir}. Run the Browser suite first — it writes each flow's "
                .'capture + the run manifest there; this command only promotes them.'
            );

            return self::SUCCESS;
        }

        $this->reportCaptureUrls($captures, $manifest);

        if (! $writing) {
            return $this->report($captures, $captureDir, $baselineDir, $manifest);
        }

        return $this->promote($captures, $captureDir, $baselineDir, $gitRoot);
    }

    /**
     * Resolve the committed-baseline destination, the git repo its drift is reported in, and the
     * registrant filter, from `--into`/`--for`.
     *
     * The HOST default (neither option) is byte-for-byte the historic behaviour: baselines under the
     * running app's base path, git drift in the app repo, every declared flow eligible. This default is
     * load-bearing — the host reference pass (ticket 26) relies on it being unchanged.
     *
     * A PACKAGE reference run names BOTH `--for=<vendor/name>` (whose flows) and `--into=<repo>` (that
     * package's own checkout). Three fail-closed guards, each a likely operator slip that must never
     * write the wrong baselines:
     *   - `--into` without `--for` refuses: dumping EVERY host flow into one package's repo is never
     *     intended, so the destination always names whose flows it receives.
     *   - a `--into` path that is not an existing directory refuses: a typo must not create a stray tree.
     *   - a `--for` package that declares no flow in this host's catalog refuses: a mistyped or
     *     not-installed package would otherwise silently promote nothing and look like success.
     *
     * @return array{0: string, 1: string, 2: ?list<string>}|int [baselineDir, gitRoot, allowedKeys] or an exit code
     */
    private function resolveTarget(FlowCatalog $catalog): array|int
    {
        $for = $this->option('for');
        $for = is_string($for) && $for !== '' ? $for : null;

        $into = $this->option('into');
        $into = is_string($into) && $into !== '' ? rtrim($into, '/') : null;

        if ($into !== null && $for === null) {
            $this->components->error(
                '--into names a target repo but --for does not say whose flows it receives. A target repo '
                .'always commits exactly one package\'s declared flows; pass --for=<vendor/name>.'
            );

            return self::FAILURE;
        }

        if ($into !== null && ! is_dir($into)) {
            $this->components->error("--into target repo {$into} is not an existing directory — refusing to record.");

            return self::FAILURE;
        }

        $allowedKeys = null;

        if ($for !== null) {
            // keysBy() answers ABSOLUTE keys (root-prefixed, e.g. `beam.flows.readings.offering`); the
            // capture filename and the rest of this command speak the RELATIVE key (`readings.offering`),
            // so strip the catalog's own root. A key two packages both declare SUPERSEDES — the later
            // registrant wins and the earlier is displaced into supersession history, which keysBy()
            // never reads — so keysBy() answers the shared key for the WINNER only. Under --for=<winner>
            // it is kept and committed into the winner's repo; under --for=<superseded> it is absent and
            // skipped, so the baseline lands in exactly one repo, never duplicated, never tie-broken by
            // this command (the catalog already resolved the winner). (strval first: keysBy returns
            // Stringable RegistryKey OBJECTS, and a strict compare against a string never matches — the
            // silent-no-op that once rejected every capture, browser-journeys 17.)
            $root = $this->catalogRoot($catalog);

            // Fail CLOSED where the read-only audit merely degrades: without the catalog root we cannot
            // strip it, so every absolute keysBy() key would miss every relative capture key and the run
            // would skip everything and exit SUCCESS ("nothing to record") — a silent green that could mask
            // a real package's flows. A write must refuse instead. Unreachable while FlowCatalog hardcodes
            // its #[IsRegistry(root: 'beam.flows')]; this guards a future catalog that does not.
            if ($root === '') {
                $this->components->error(
                    "Cannot resolve the flow catalog's root key, so --for={$for} cannot be matched against the "
                    .'captured flows — refusing to record rather than silently committing nothing.'
                );

                return self::FAILURE;
            }

            $allowedKeys = array_values(array_unique(array_map(
                fn ($abs): string => $this->relativize((string) $abs, $root),
                $catalog->keysBy($for),
            )));

            if ($allowedKeys === []) {
                $this->components->error(
                    "--for={$for} declares no flow in this host's catalog — refusing to record. Check the "
                    .'package name and that the package is installed in this host.'
                );

                return self::FAILURE;
            }
        }

        $baselineDir = $into !== null
            ? $into.'/'.self::BASELINE_DIR
            : base_path(self::BASELINE_DIR);

        $gitRoot = $into ?? base_path();

        return [$baselineDir, $gitRoot, $allowedKeys];
    }

    /**
     * The repo checks (browser-journeys 35), run in both modes before any capture is read. False means one
     * of them refused and has said why. In order:
     *
     *   1. git can be asked about `$gitRoot`. A check that did not look must not read as green, so a target
     *      that is not a work tree (or a git that does not run) exits 1.
     *   2. No component of the baseline path is a symbolic link. It runs before every git probe of a path under
     *      it, because git cannot answer a pathspec beyond one; one pointed at the capture directory would also be
     *      emptied at each run's start.
     *   3. The legacy guard: `$gitRoot` tracks no PNG under the pre-35 directory or the capture directory. There is
     *      no dual read. The message names the directory found: under the old baseline name, restore and `git mv`
     *      each tracked file (never the directory, which on a case-insensitive volume is the capture directory too);
     *      under the capture directory, untrack them as committed captures.
     *   4. No baseline committed at HEAD is deleted from the work tree, staged or not. This is the hazard
     *      ticket 26 met: the plugin's run-start clear deleted tracked baselines and the check exited 0.
     *      `git diff --diff-filter=D HEAD` sees a staged deletion; `git ls-files --deleted` would not. A
     *      repo with no commit has nothing to compare and passes, with a line saying so. A capture with no
     *      baseline yet is not this check's business: it is reported as `new`.
     *   5. The capture directory is gitignored in the app repo, and the baseline directory is not ignored in
     *      `$gitRoot`. The write path refuses on either. `--check` (and any report) warns on the first, so a
     *      developer's Mac still gets its report, and refuses on the second, which hides every baseline.
     */
    private function repoIsSound(string $gitRoot, bool $writing): bool
    {
        $inside = $this->git($gitRoot, ['rev-parse', '--is-inside-work-tree']);

        if ($inside === null || ! $inside->successful() || trim($inside->output()) !== 'true') {
            $this->components->error(
                "Could not ask git about {$gitRoot}: it is not a git work tree, or git did not run. The check for "
                .'deleted baselines did not run, so nothing was recorded or reported.'
            );

            return false;
        }

        // A symlinked baseline directory is refused by name, before any git probe of a path under it. Pointed at
        // the capture directory it would be emptied by the plugin's run-start clear; pointed anywhere, git cannot
        // answer a pathspec beyond a symbolic link (it exits 128: the ls-files, diff and ignore probes below),
        // which would otherwise surface as a misleading "could not ask git". Each component is checked (tests,
        // tests/Browser, tests/Browser/baselines): a symlinked parent breaks the same probes.
        $prefix = $gitRoot;

        foreach (explode('/', self::BASELINE_DIR) as $part) {
            $prefix .= '/'.$part;

            if (is_link($prefix)) {
                $this->components->error(
                    "{$prefix} is a symbolic link. Baselines must live in a real directory inside the repo, apart "
                    .'from the capture directory the browser suite empties at the start of every run, so nothing was '
                    .'recorded or reported.'
                );

                return false;
            }
        }

        $legacy = $this->git($gitRoot, ['ls-files', '-z', '--', ...self::LEGACY_BASELINE_DIRS]);

        if ($legacy === null || ! $legacy->successful()) {
            $this->components->error("Could not list the files git tracks in {$gitRoot}, so nothing was recorded or reported.");

            return false;
        }

        $legacyPngs = array_values(array_filter(
            explode("\0", $legacy->output()),
            static fn (string $path): bool => str_ends_with(strtolower($path), '.png'),
        ));

        if ($legacyPngs !== []) {
            // Name the directory git actually tracks them under (the index keeps its case). Under the lower-case
            // pre-35 baseline name they are baselines to move; under the capture directory they are committed
            // captures, which belong in no baseline directory.
            foreach (self::LEGACY_BASELINE_DIRS as $dir) {
                $under = array_filter($legacyPngs, static fn (string $path): bool => str_starts_with($path, $dir.'/'));

                if ($under === []) {
                    continue;
                }

                $this->components->error($dir === self::CAPTURE_DIR
                    ? "{$gitRoot} tracks ".count($under)." PNG(s) under {$dir}, the capture directory the browser "
                        .'suite empties at the start of every run. Those are committed captures, not baselines. '
                        ."Untrack them (git rm -r --cached -- {$dir}), ignore /{$dir}/, commit, then run this again."
                    : "{$gitRoot} still tracks ".count($under)." baseline PNG(s) under {$dir}. Baselines now live in "
                        .self::BASELINE_DIR.', apart from the directory the browser suite empties at the start of '
                        .'every run. Move only the tracked files, then run this again: '
                        ."(1) git restore --worktree -- {$dir}, since the suite's run-start clear may have deleted them; "
                        .'(2) mkdir -p '.self::BASELINE_DIR.", then git mv each file that git ls-files {$dir} lists into "
                        .self::BASELINE_DIR.'/ (git ls-files -z '.$dir.' | xargs -0 -I{} git mv {} '.self::BASELINE_DIR.'/); '
                        .'(3) check that git status shows only renames into '.self::BASELINE_DIR.', then commit. '
                        .'Do not git mv the directory itself: on a case-insensitive volume it is the capture directory '
                        .'too, so untracked captures would move with it, and an existing '.self::BASELINE_DIR
                        .' would get it nested inside.'
                );
            }

            return false;
        }

        $head = $this->git($gitRoot, ['rev-parse', '--verify', '--quiet', 'HEAD']);

        if ($head === null) {
            $this->components->error("Could not ask git for HEAD in {$gitRoot}. The check for deleted baselines did not run.");

            return false;
        }

        if (! $head->successful()) {
            $this->components->info("{$gitRoot} has no commit yet, so there is no committed baseline to check against.");
        } else {
            $deleted = $this->git($gitRoot, ['diff', '--name-only', '--diff-filter=D', 'HEAD', '--', self::BASELINE_DIR]);

            if ($deleted === null || ! $deleted->successful()) {
                $this->components->error("git diff did not run in {$gitRoot}. The check for deleted baselines did not run.");

                return false;
            }

            $missing = array_values(array_filter(array_map('trim', explode("\n", $deleted->output()))));

            if ($missing !== []) {
                $this->components->error(
                    count($missing).' baseline(s) committed at HEAD are deleted from the work tree. Restore them '
                    .'(git restore --staged --worktree -- '.self::BASELINE_DIR.') or commit the deletion if it was '
                    .'meant. Deleted: '.implode(', ', $missing)
                );

                return false;
            }
        }

        $captureIgnored = $this->isIgnored(base_path(), self::CAPTURE_DIR);
        $baselineIgnored = $this->isIgnored($gitRoot, self::BASELINE_DIR);

        if ($baselineIgnored !== false) {
            $this->components->error($baselineIgnored === null
                ? "Could not ask git whether {$gitRoot} ignores ".self::BASELINE_DIR.', so nothing was recorded or reported.'
                : "{$gitRoot} ignores ".self::BASELINE_DIR.', so no baseline written there could be committed. '
                    .'Remove the ignore rule that matches it (git check-ignore -v '.self::BASELINE_DIR.'/x.png names it).');

            return false;
        }

        if ($captureIgnored !== true) {
            $why = $captureIgnored === null
                ? 'Could not ask git whether the app repo ignores '.self::CAPTURE_DIR.'.'
                : 'The app repo does not ignore '.self::CAPTURE_DIR.', so a capture could be committed by mistake. '
                    .'Add /'.self::CAPTURE_DIR.'/ to its .gitignore.';

            if ($writing) {
                $this->components->error($why.' Refusing to record.');

                return false;
            }

            $this->components->warn($why);
        }

        return true;
    }

    /**
     * Whether git in `$cwd` ignores a path under `$dir` (one probe file name; it need not exist). Null when git
     * could not answer (not a work tree, or git did not run).
     */
    private function isIgnored(string $cwd, string $dir): ?bool
    {
        $result = $this->git($cwd, ['check-ignore', '--quiet', '--', $dir.'/.beam-ignore-probe.png']);

        return match ($result?->exitCode()) {
            0 => true,
            1 => false,
            default => null,
        };
    }

    /**
     * Run git in `$cwd`; null when the process could not start or did not finish.
     *
     * @param  list<string>  $args
     */
    private function git(string $cwd, array $args): ?ProcessResult
    {
        try {
            return Process::path($cwd)->timeout(30)->run(['git', ...$args]);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The run manifest: the set of `flow`+`role` keys the latest run ENTERED (so actually captured), plus the
     * file's mtime as the run marker. Null when the manifest is absent (no run evidence). A `skipped-deviation`
     * row is excluded — that flow produced no capture. Also read: the run id from the header row, and each
     * `captured` row's page URL keyed by capture basename (browser-journeys 35, finding 3).
     *
     * @return array{entered: array<string, true>, mtime: int, run: ?string, urls: array<string, string>}|null
     */
    private function readManifest(string $captureDir): ?array
    {
        $path = $captureDir.'/flow-results.jsonl';

        if (! is_file($path)) {
            return null;
        }

        $entered = [];
        $run = null;
        $urls = [];

        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $row = json_decode($line, true);

            if (! is_array($row)) {
                continue; // malformed lines are ignored
            }

            $outcome = $row['outcome'] ?? null;

            if ($outcome === null && is_string($row['run'] ?? null)) {
                $run ??= $row['run']; // the run header (FlowRun::appendRow)
            } elseif ($outcome === FlowOutcome::Captured->value && is_string($row['capture'] ?? null)) {
                $urls[basename($row['capture'], '.png')] = (string) ($row['url'] ?? '');
            } elseif ($outcome === FlowOutcome::Entered->value) {
                $entered[$this->manifestKey((string) ($row['flow'] ?? ''), $row['role'] ?? null)] = true;
            }
            // skipped-deviation flows capture nothing
        }

        return ['entered' => $entered, 'mtime' => (int) filemtime($path), 'run' => $run, 'urls' => $urls];
    }

    /**
     * Print the page URL each capture was taken from (browser-journeys 35, finding 3), so the operator can see
     * a capture came from the app under test. Informational only: no URL is refused yet, because whether a
     * tenant-host test loads a loopback URL is unmeasured. A capture with no `captured` row (a test that calls
     * `screenshot(filename:)` itself) shows as unrecorded.
     *
     * @param  list<array{name: string, fresh: bool}>  $captures
     * @param  array{entered: array<string, true>, mtime: int, run: ?string, urls: array<string, string>}|null  $manifest
     */
    private function reportCaptureUrls(array $captures, ?array $manifest): void
    {
        if ($manifest === null) {
            return;
        }

        $this->components->info('Capture page URLs (run '.($manifest['run'] ?? 'unrecorded').'):');

        foreach ($captures as $c) {
            $url = $manifest['urls'][$c['name']] ?? null;
            $this->line('  '.$c['name'].'  '.($url ?? '(url unrecorded)'));
        }
    }

    /** The manifest lookup key for a flow+role pair (role is nullable). */
    private function manifestKey(string $flow, ?string $role): string
    {
        return $flow."\0".($role ?? '');
    }

    /**
     * The fresh captures to promote: every `.png` under the capture dir whose basename is a valid
     * `<key>[--<role>]@<width>` naming a DECLARED flow that the manifest shows was ENTERED, optionally narrowed
     * by `--flow`. Each is tagged `fresh` — false when it predates the latest run (see the staleness guard).
     *
     * @param  array{entered: array<string, true>, mtime: int, run: ?string, urls: array<string, string>}|null  $manifest
     * @param  list<string>|null  $allowedKeys  the registrant filter (relative keys), or null for no filter (host default)
     * @param  list<string>  $registrantSkipped  OUT: captures of a DECLARED flow dropped because another package declared it
     * @return list<array{name: string, fresh: bool}>
     */
    private function gatherCaptures(
        string $captureDir,
        FlowCatalog $catalog,
        ?array $manifest,
        ?array $allowedKeys = null,
        array &$registrantSkipped = [],
    ): array {
        if (! is_dir($captureDir)) {
            return [];
        }

        $only = (array) $this->option('flow');
        $found = [];

        foreach (glob($captureDir.'/*.png') ?: [] as $path) {
            $name = basename($path, '.png');
            [$key, $role] = $this->partsOf($name);

            // Membership via has(), NOT in_array($key, $catalog->keys()): keys() returns Stringable
            // RegistryKey OBJECTS, so a strict string compare never matched and every capture was
            // silently rejected (browser-journeys 17). has() door-normalizes the key as register() does.
            if ($key === null || ! $catalog->has($key)) {
                continue; // not a flow baseline (results file, stray capture, undeclared key)
            }

            // Registrant filter (--for): a DECLARED flow whose registrant is some OTHER package is listed
            // as skipped (never written), so a package reference run touches only its own baselines. The
            // allowed set is relative keys; a re-declared key supersedes, so it is in the set for the
            // WINNER only — under the winner's --for it is written, under the superseded declarer's --for
            // it is absent and skipped here, landing in exactly one repo.
            if ($allowedKeys !== null && ! in_array($key, $allowedKeys, true)) {
                $registrantSkipped[] = $name;

                continue;
            }

            if ($only !== [] && ! in_array($key, $only, true)) {
                continue;
            }

            // Staleness layer 2: only a capture the latest run actually ENTERED is promotable.
            if ($manifest !== null && ! isset($manifest['entered'][$this->manifestKey($key, $role)])) {
                continue;
            }

            $fresh = $manifest === null
                ? true
                : filemtime($path) >= $manifest['mtime'] - self::RUN_WINDOW_SECONDS;

            $found[] = ['name' => $name, 'fresh' => $fresh];
        }

        usort($found, static fn (array $a, array $b): int => $a['name'] <=> $b['name']);

        return $found;
    }

    /**
     * The flow key + role embedded in a baseline basename `<key>[--<role>]@<width>`, or `[null, null]` if the
     * name is not one.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function partsOf(string $name): array
    {
        if (! str_contains($name, '@')) {
            return [null, null];
        }

        $beforeWidth = substr($name, 0, (int) strrpos($name, '@'));

        if (str_contains($beforeWidth, '--')) {
            $at = (int) strpos($beforeWidth, '--');
            $key = substr($beforeWidth, 0, $at);
            $role = substr($beforeWidth, $at + 2);
        } else {
            $key = $beforeWidth;
            $role = null;
        }

        try {
            Flow::assertValidKey($key);
        } catch (\InvalidArgumentException) {
            return [null, null];
        }

        return [$key, $role];
    }

    /**
     * WRITE path (record host): promote each FRESH capture over its committed baseline, then report the git
     * drift that produced. Staleness layer 3 is fail-closed — if any capture predates the latest run AND
     * differs from its baseline, the whole promote aborts (writing nothing) so an old baseline is never
     * silently committed.
     *
     * @param  list<array{name: string, fresh: bool}>  $captures
     */
    private function promote(array $captures, string $captureDir, string $baselineDir, string $gitRoot): int
    {
        if (! is_dir($baselineDir) && ! @mkdir($baselineDir, 0775, true) && ! is_dir($baselineDir)) {
            $this->components->error("Could not create baseline directory {$baselineDir}.");

            return self::FAILURE;
        }

        $staleDiffering = [];

        foreach ($captures as $c) {
            if ($c['fresh']) {
                continue;
            }

            $baseline = $baselineDir.'/'.$c['name'].'.png';

            if (! is_file($baseline) || sha1_file($baseline) !== sha1_file($captureDir.'/'.$c['name'].'.png')) {
                $staleDiffering[] = $c['name'];
            }
        }

        if ($staleDiffering !== []) {
            $this->components->error(
                count($staleDiffering).' capture(s) predate the latest run but differ from their baseline — '
                .'refusing to promote a stale baseline. Re-run the Browser suite, then record. Stale: '
                .implode(', ', $staleDiffering)
            );

            return self::FAILURE;
        }

        $promoted = 0;
        $failed = [];

        foreach ($captures as $c) {
            if (! $c['fresh']) {
                continue; // stale but identical to its baseline — nothing to promote
            }

            $src = $captureDir.'/'.$c['name'].'.png';
            $dst = $baselineDir.'/'.$c['name'].'.png';

            // With distinct directory names a capture and its baseline are never one file. If they are (a symlinked
            // or re-folded baseline directory), the plugin's next run-start clear would delete the baseline, so this
            // fails closed rather than counting it. The test is DEVICE+INODE identity: macOS realpath() keeps the
            // requested case and cannot reveal a fold. Every real copy is VERIFIED: a failed write is never reported
            // as promoted (the RegistryKey silent-success class, browser-journeys 17).
            if ($this->isSameFile($src, $dst) || ! @copy($src, $dst)) {
                $failed[] = $c['name'];

                continue;
            }

            $promoted++;
        }

        if ($failed !== []) {
            $this->components->error(
                count($failed).' capture(s) could not be written to the committed baseline — NOT promoted. '
                .'Check the baseline directory is writable and is not the capture directory, then re-record. Failed: '
                .implode(', ', $failed)
            );

            return self::FAILURE;
        }

        $this->components->info("{$promoted} baseline(s) promoted on the record host.");
        $this->reportGitDrift($baselineDir, $gitRoot);

        return self::SUCCESS;
    }

    /**
     * Whether two paths are the SAME physical file (same device + inode), which realpath() cannot reveal on a
     * case-insensitive volume. False if either path is absent (e.g. a first-time baseline) or they are distinct.
     */
    private function isSameFile(string $a, string $b): bool
    {
        if (! is_file($a) || ! is_file($b)) {
            return false;
        }

        $sa = @stat($a);
        $sb = @stat($b);

        return $sa !== false && $sb !== false
            && $sa['dev'] === $sb['dev'] && $sa['ino'] === $sb['ino'];
    }

    /** Off the record host, say why (the gate's reason, a runner reason code among them) before anything else. */
    private function warnIfNotRecordHost(): void
    {
        if (! $this->isRecordHost()) {
            $this->components->warn(
                'Not the designated record host — refusing to write baselines ('.$this->gateReason().
                '). Reporting drift only; exit unaffected.'
            );
        }
    }

    /**
     * COMPARE path (off the record host, or `--check`): byte-compare each fresh capture against its committed
     * baseline, print changed / new / unchanged / stale-refused, and exit 0 — NEVER fail on appearance
     * (done-when 5: the tolerance diff engine is out of scope, so a comparison is EXACT bytes and is
     * informational only). A stale-differing capture is shown as it WOULD be refused on the record host.
     *
     * @param  list<array{name: string, fresh: bool}>  $captures
     * @param  array{entered: array<string, true>, mtime: int, run: ?string, urls: array<string, string>}|null  $manifest
     */
    private function report(array $captures, string $captureDir, string $baselineDir, ?array $manifest): int
    {
        $this->warnIfNotRecordHost();

        if ($manifest === null) {
            $this->components->warn(
                'No run manifest (flow-results.jsonl) — cannot confirm these captures are from a fresh run; '
                .'reporting on whatever is present.'
            );
        }

        [$changed, $new, $same, $stale] = [0, 0, 0, 0];

        foreach ($captures as $c) {
            $name = $c['name'];
            $baseline = $baselineDir.'/'.$name.'.png';
            $differs = ! is_file($baseline) || sha1_file($baseline) !== sha1_file($captureDir.'/'.$name.'.png');

            if (! $c['fresh'] && $differs) {
                $stale++;
                $this->line("  <fg=magenta>stale</>     {$name}  (predates latest run; would be REFUSED)");
            } elseif (! is_file($baseline)) {
                $new++;
                $this->line("  <fg=yellow>new</>       {$name}");
            } elseif ($differs) {
                $changed++;
                $this->line("  <fg=red>changed</>   {$name}");
            } else {
                $same++;
            }
        }

        $this->components->info(
            "Drift: {$changed} changed, {$new} new, {$same} unchanged, {$stale} stale-refused (".count($captures).' captures).'
        );

        return self::SUCCESS;
    }

    /**
     * Print `git status`/`git diff --stat` scoped to the committed baseline directory (done-when: drift on
     * the record host). Git runs in `$gitRoot` — the running app by default, or the `--into` target repo on
     * a package reference run, so the drift is reported in the repo that actually receives the commit.
     */
    private function reportGitDrift(string $baselineDir, string $gitRoot): void
    {
        $status = Process::path($gitRoot)->run(['git', 'status', '--porcelain', '--', $baselineDir]);

        if (trim($status->output()) === '') {
            $this->components->info('No baseline drift — committed screenshots already match the fresh captures.');

            return;
        }

        $this->line($status->output());
        $this->line(Process::path($gitRoot)->run(['git', 'diff', '--stat', '--', $baselineDir])->output());
    }

    /** WRITE gate: the determinism signature (A) AND the single-host designation (B). Both required. */
    private function isRecordHost(): bool
    {
        return $this->determinismSignature() && $this->designated();
    }

    /** (A) Byte-determinism signature: a macOS arm64 host with the lock-pinned Chromium. */
    private function determinismSignature(): bool
    {
        return PHP_OS_FAMILY === 'Darwin' && php_uname('m') === 'arm64' && $this->hasPinnedChromium();
    }

    /**
     * (A, Chromium leg) the EXACT lock-pinned Chromium revision is installed.
     *
     * Asks the host's browser runner which revision it launches ({@see probeChromium()}); the installed
     * Playwright is itself pinned by the app's committed JS lock. Then asserts the matching
     * `chromium-<revision>` browser directory is present in a Playwright browsers root.
     * An arch-twin (Darwin+arm64) carrying a DIFFERENT Chromium revision therefore fails (A) and cannot
     * promote divergent baselines. Fails closed: an unresolvable registry or a missing exact revision dir is
     * NOT a record host.
     */
    private function hasPinnedChromium(): bool
    {
        $revision = $this->pinnedChromiumRevision();

        if ($revision === null) {
            return false;
        }

        foreach ($this->browserRoots() as $dir) {
            if (is_dir($dir.'/chromium-'.$revision)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The exact Chromium revision the host's browser runner would launch. Null (fail closed) when the runner
     * cannot answer; {@see probeChromium()} keeps the reason for {@see gateReason()}.
     */
    private function pinnedChromiumRevision(): ?string
    {
        return $this->probeChromium()['revision'];
    }

    /**
     * Gate A asks the runner, not fixed paths (browser-journeys 35). It starts `./node_modules/.bin/playwright`
     * from base_path(), the command and directory pest-plugin-browser itself uses, with NODE_OPTIONS extended
     * (never replaced) by `--require` of the preload beam ships in `resources/playwright/`. Node loads the
     * preload before the runner's own script; it follows that install's declared chain to `playwright-core`
     * one link at a time, prints the `chromium` revision from its `browsers.json` as one JSON line, and exits
     * before the runner's code runs. So a pnpm isolated install (a shell shim, symlinked packages) answers
     * with the revision the runner really uses, and an unrelated top-level `playwright-core` cannot answer
     * for it. Fixed paths did neither: on a pnpm host `node_modules/playwright-core` does not exist.
     *
     * Each failure has a reason code: `runner-missing`, `node-unavailable` (the process did not start, the
     * shell could not find node, or it ran past {@see PROBE_TIMEOUT_SECONDS}), `runner-unrecognized` (the
     * runner's package is neither `@playwright/test` nor `playwright`, or no answer came back),
     * `chain-unresolved` and `browsers-json-unreadable`.
     *
     * @return array{revision: ?string, reason: ?string}
     */
    private function probeChromium(): array
    {
        return $this->chromiumProbe ??= $this->askRunner();
    }

    /** @return array{revision: ?string, reason: ?string} */
    private function askRunner(): array
    {
        if (! is_file(base_path('node_modules/.bin/playwright'))) {
            return ['revision' => null, 'reason' => 'runner-missing'];
        }

        $existing = getenv('NODE_OPTIONS');
        $nodeOptions = trim((is_string($existing) ? $existing : '').' --require "'.self::probePreload().'"');

        try {
            $result = Process::path(base_path())
                ->env(['NODE_OPTIONS' => $nodeOptions])
                ->timeout(self::PROBE_TIMEOUT_SECONDS)
                ->run(['./node_modules/.bin/playwright', '--version']);
        } catch (\Throwable) {
            return ['revision' => null, 'reason' => 'node-unavailable'];
        }

        foreach (preg_split('/\R/', $result->output()) ?: [] as $line) {
            $row = json_decode(trim($line), true);
            $answer = is_array($row) ? ($row[self::PROBE_KEY] ?? null) : null;

            if (! is_array($answer)) {
                continue;
            }

            $revision = $answer['revision'] ?? null;

            if (is_string($revision) && $revision !== '') {
                return ['revision' => $revision, 'reason' => null];
            }

            $error = $answer['error'] ?? null;

            return [
                'revision' => null,
                'reason' => in_array($error, ['runner-unrecognized', 'chain-unresolved', 'browsers-json-unreadable'], true)
                    ? $error
                    : 'runner-unrecognized',
            ];
        }

        // No answer line. 126/127 is the shell failing to run node; anything else ran without the preload
        // (a wrapper that clears NODE_OPTIONS), which is fail-closed too.
        return [
            'revision' => null,
            'reason' => in_array($result->exitCode(), [126, 127], true) ? 'node-unavailable' : 'runner-unrecognized',
        ];
    }

    /** The preload gate A passes to the runner's Node. */
    public static function probePreload(): string
    {
        return dirname(__DIR__, 2).'/resources/playwright/chromium-revision-probe.cjs';
    }

    /**
     * The Playwright browsers roots to look in: the `PLAYWRIGHT_BROWSERS_PATH` override first, then the
     * per-OS default cache (macOS `~/Library/Caches/ms-playwright`, Linux `~/.cache/ms-playwright`). Both
     * default candidates are offered regardless of OS so a misdetected home still resolves; the determinism
     * signature already constrains the host to Darwin/arm64.
     *
     * @return list<string>
     */
    private function browserRoots(): array
    {
        $home = $_SERVER['HOME'] ?? '';

        return array_values(array_filter([
            getenv('PLAYWRIGHT_BROWSERS_PATH') ?: null,
            $home !== '' ? $home.'/Library/Caches/ms-playwright' : null,
            $home !== '' ? $home.'/.cache/ms-playwright' : null,
        ]));
    }

    /** (B) The operator-set single-host designation marker is present and truthy (set on tots only). */
    private function designated(): bool
    {
        return filter_var(env(self::RECORD_HOST_MARKER), FILTER_VALIDATE_BOOLEAN);
    }

    /** Which gate leg failed, for the off-host message (never a silent refusal). */
    private function gateReason(): string
    {
        $missing = [];

        if (PHP_OS_FAMILY !== 'Darwin' || php_uname('m') !== 'arm64') {
            $missing[] = 'not macOS/arm64';
        } elseif (! $this->hasPinnedChromium()) {
            $probe = $this->probeChromium();
            $missing[] = $probe['revision'] === null
                ? 'no lock-pinned Chromium: '.$probe['reason']
                : "no lock-pinned Chromium: chromium-{$probe['revision']} is not installed";
        }

        if (! $this->designated()) {
            $missing[] = self::RECORD_HOST_MARKER.' not set';
        }

        return implode('; ', $missing);
    }

    /* ---------------- registrant filter key-space (mirrors FlowDoctorAudit) ---------------- */

    /**
     * The catalog's own declared root (`beam.flows`), read off its {@see IsRegistry} attribute rather than
     * hardcoded, so a capture's RELATIVE key can be compared against the ABSOLUTE keys {@see FlowCatalog::keysBy()}
     * answers. `''` when the attribute cannot be read — a miss degrades to treating keys as already relative,
     * exactly as {@see \Splicewire\Beam\Doctor\FlowDoctorAudit} does.
     */
    private function catalogRoot(FlowCatalog $catalog): string
    {
        try {
            $attributes = (new \ReflectionClass($catalog))->getAttributes(IsRegistry::class);

            if ($attributes === []) {
                return '';
            }

            $root = $attributes[0]->newInstance()->root;

            return $root;
        } catch (\Throwable) {
            return '';
        }
    }

    /** Strip the catalog root prefix from an absolute key, yielding the relative key a capture is named by. */
    private function relativize(string $absolute, string $root): string
    {
        if ($root === '') {
            return $absolute;
        }

        $prefix = $root.'.';

        return str_starts_with($absolute, $prefix) ? substr($absolute, strlen($prefix)) : $absolute;
    }
}
