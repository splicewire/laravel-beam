<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Pest\TestSuite as PestTestSuite;
use PHPUnit\Framework\SkippedWithMessageException;
use Rushing\Popcorn\Registries\Registrant;
use Splicewire\Beam\Conformance\BeamManifest;
use Splicewire\Beam\Flows\DeclaresFlows;
use Splicewire\Beam\Flows\FlowCatalog;
use Splicewire\Beam\Flows\FlowDeclaration;
use Splicewire\Beam\Flows\Gates\AlwaysOn;
use Splicewire\Beam\Flows\ListsFlows;
use Splicewire\Beam\Testing\Flow;
use Splicewire\Beam\Testing\FlowOutcome;
use Splicewire\Beam\Testing\FlowRun;
use Splicewire\Beam\Testing\FlowScreenshot;
use Splicewire\Beam\Tests\Fixtures\Testing\PlainPhpunitFlowCase;
use Splicewire\Beam\Tests\TestCase;

use function Splicewire\Beam\Testing\flow;

uses(TestCase::class, RefreshDatabase::class);

class HelperFixtureFlows implements DeclaresFlows
{
    use ListsFlows;

    public static function flows(): array
    {
        return [
            new FlowDeclaration('account.security', 'Security', ['security.edit'], AlwaysOn::class, null, ['owner', 'solo']),
            new FlowDeclaration('auth.register', 'Registration', ['register'], AlwaysOn::class, null, []),
        ];
    }
}

/** Declare the fixture flows + bind a BEAM.md manifest fixture, so flow() resolves against them. */
function helperSetup(string $manifestBody = ''): void
{
    $catalog = app(FlowCatalog::class);
    Registrant::scoped('fixture/pkg', fn () => $catalog->declare(HelperFixtureFlows::class));
    app()->instance(BeamManifest::class, BeamManifest::parse("---\n{$manifestBody}\n---\n# h\n"));
    @unlink(FlowRun::resultsPath());
}

/** Every decoded line of the results file (the run header included). */
function resultRows(?string $path = null): array
{
    return array_values(array_map(
        fn (string $l) => json_decode($l, true),
        array_filter(explode("\n", (string) @file_get_contents($path ?? FlowRun::resultsPath())))
    ));
}

/** The flow rows only: every row that carries an `outcome` (the run header does not). */
function flowRows(?string $path = null): array
{
    return array_values(array_filter(resultRows($path), fn (array $r) => isset($r['outcome'])));
}

/** A stand-in for pest-plugin-browser's page: records the screenshot filename and answers url(). */
class FakeCapturePage
{
    public ?string $shotFilename = null;

    public function __construct(private string $url) {}

    public function screenshot(bool $fullPage = true, ?string $filename = null): self
    {
        $this->shotFilename = $filename;

        return $this;
    }

    public function url(): string
    {
        return $this->url;
    }
}

beforeEach(function () {
    // The kept per-run files go under storage_path(); point it at a throwaway dir so a test never writes
    // into the testbench skeleton.
    $this->keptStorage = sys_get_temp_dir().'/bj35f3-storage-'.bin2hex(random_bytes(6));
    @mkdir($this->keptStorage, 0775, true);
    app()->useStoragePath($this->keptStorage);
});

afterEach(function () {
    @unlink(FlowRun::resultsPath());

    foreach (glob(FlowRun::keptRunsDir().'/*.jsonl') ?: [] as $f) {
        @unlink($f);
    }

    @rmdir(FlowRun::keptRunsDir());
    @rmdir($this->keptStorage.'/framework/testing');
    @rmdir($this->keptStorage.'/framework');
    @rmdir($this->keptStorage);
});

// ── pure logic (also covered by the standalone smoke; here through the suite) ────────────────────

it('names a screenshot by the flow key, keeping dots, with role and width', function () {
    expect(Flow::screenshotName('account.security.passkeys', 'owner', 1280))->toBe('account.security.passkeys--owner@1280')
        // the collision pair is two distinct filenames at a given width
        ->and(Flow::screenshotName('account.security.passkeys', null, 1280))
        ->not->toBe(Flow::screenshotName('account.security-passkeys', null, 1280));
});

it('suffixes the capture filename with .png even when the flow key carries a dot', function (string $raw, string $expected) {
    // pest-plugin-browser's screenshot(filename:) only auto-appends .png when the filename has no
    // extension; a dotted flow key (e.g. readings.offering@1280) reads as already-extensioned, so the
    // capture lands WITHOUT .png and record-baselines (which globs *.png) promotes nothing on every
    // host. FlowScreenshot::name() must carry the .png so a dotted key resolves to a real .png file.
    expect((new FlowScreenshot($raw))->name())->toBe($expected);
})->with([
    ['readings.offering@1280', 'readings.offering@1280.png'],
    ['subscribe.door@1280', 'subscribe.door@1280.png'],
    ['account.security.passkeys--owner@1280', 'account.security.passkeys--owner@1280.png'],
    // idempotent: an already-suffixed name is not doubled
    ['auth.login@1280.png', 'auth.login@1280.png'],
]);

it('refuses a key with a double dash, a dot-folded segment or upper-case', function (string $key) {
    Flow::assertValidKey($key);
})->throws(InvalidArgumentException::class)->with(['account.sec--x', 'Account.security', 'account.2fa']);

// ── the helper on a non-deviated flow: enters, records, names ────────────────────────────────────

it('enters a non-deviated flow, writes an entered FlowResultData row, and returns the screenshot name', function () {
    helperSetup(); // no deviations

    $shot = flow('account.security', role: 'owner');

    expect($shot->name())->toBe('account.security--owner@1280.png');

    $rows = flowRows();
    expect($rows)->toHaveCount(1)
        ->and($rows[0]['flow'])->toBe('account.security')
        ->and($rows[0]['role'])->toBe('owner')
        ->and($rows[0]['package'])->toBe('fixture/pkg')
        ->and($rows[0]['outcome'])->toBe(FlowOutcome::Entered->value)
        ->and($rows[0]['reason'])->toBeNull()
        // (file, test) is the Sweep's join key (ticket 02 U1). Pest 4's JUnit logger writes testcase@name as the
        // TestDox description and testcase@file as `<root-relative file>::<description>`, not the
        // `__pest_evaluable_` method name. The row carries the same two values, so it joins on
        // (file, test) == (testcase@file before `::`, testcase@name). Measured on numero, serial and --parallel
        // (browser-journeys 22); the earlier `__pest_evaluable_` expectation joined 0 of 12.
        ->and($rows[0]['test'])->toBe('it enters a non-deviated flow, writes an entered FlowResultData row, and returns the screenshot name')
        ->and($rows[0]['file'])->toBe('tests/Testing/FlowHelperTest.php');
});

it('records a plain PHPUnit test when Pest is installed but no Pest suite is initialized', function () {
    helperSetup();

    // A host running plain PHPUnit has Pest autoloadable, but nothing has initialized Pest's suite. In that
    // case Pest\TestSuite::getInstance() throws InvalidPestCommand. Clear the instance for the duration of
    // the call, then restore it so the rest of this Pest run is unaffected.
    $instance = new ReflectionProperty(PestTestSuite::class, 'instance');
    $saved = $instance->getValue();
    $instance->setValue(null, null);

    try {
        $shot = FlowRun::record(new PlainPhpunitFlowCase('testRecordsAFlow'), 'auth.register', null, 1280);
    } finally {
        $instance->setValue(null, $saved);
    }

    $rows = flowRows();
    expect($shot->name())->toBe('auth.register@1280.png')
        ->and($rows)->toHaveCount(1)
        ->and($rows[0]['test'])->toBe('testRecordsAFlow')
        // no Pest root, so the class file is made relative to the working directory (the package root here)
        ->and($rows[0]['file'])->toBe('tests/Fixtures/Testing/PlainPhpunitFlowCase.php');
});

it('resolves the winner of a superseded key — records the later registrant, never the displaced one', function () {
    helperSetup(); // fixture/pkg declares account.security FIRST

    // A second package re-declares the SAME key LAST → it supersedes fixture/pkg and becomes the sole
    // live winner. The helper must record the WINNER, not refuse the key as ambiguous and not fall back
    // to the first registrant. Order is pinned by this register() call coming after helperSetup().
    $catalog = app(FlowCatalog::class);
    $catalog->register(
        'account.security',
        new FlowDeclaration('account.security', 'Security (later)', ['security.edit'], AlwaysOn::class, null, ['owner', 'solo']),
        'later/pkg',
    );

    $shot = flow('account.security', role: 'owner');
    expect($shot->name())->toBe('account.security--owner@1280.png');

    $rows = flowRows();
    expect($rows)->toHaveCount(1)
        ->and($rows[0]['flow'])->toBe('account.security')
        // the WINNER (later registrant) is recorded, not the displaced fixture/pkg.
        ->and($rows[0]['package'])->toBe('later/pkg')
        ->and($rows[0]['outcome'])->toBe(FlowOutcome::Entered->value);
});

// ── the helper on a deviated flow: skips with the Deviation reason, records skipped-deviation ─────

it('skips a deviated flow with the covering Deviation reason and records it', function () {
    helperSetup(<<<'YAML'
deviations:
  - branch: account
    status: partial
    flows: [security]
    note: no end-user security surface in this brand
YAML);

    // flow() calls markTestSkipped, which throws SkippedWithMessageException — catch it so this wrapper
    // test asserts the behaviour rather than itself being skipped.
    $skip = null;
    try {
        flow('account.security', role: 'owner');
    } catch (SkippedWithMessageException $e) {
        $skip = $e->getMessage();
    }

    expect($skip)->toBe('no end-user security surface in this brand');

    $rows = flowRows();
    expect($rows[0]['outcome'])->toBe(FlowOutcome::SkippedDeviation->value)
        ->and($rows[0]['reason'])->toBe('no end-user security surface in this brand');
});

// ── browser-journeys 35, finding 3: run header, kept per-run file, captured rows with the page URL ──

it('opens a run with a header row and keeps every row in that run kept file', function () {
    helperSetup();

    flow('account.security', role: 'owner');
    flow('account.security', role: 'solo');

    $all = resultRows();
    expect($all)->toHaveCount(3)
        ->and($all[0])->not->toHaveKey('outcome')
        ->and($all[0]['run'])->toMatch('/^\d{8}T\d{6}Z-[0-9a-f]{8}$/')
        ->and($all[0]['started'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/')
        ->and(array_column(flowRows(), 'role'))->toBe(['owner', 'solo']);

    // one run, one kept file, byte-identical to the results file
    $kept = glob(FlowRun::keptRunsDir().'/*.jsonl');
    expect($kept)->toHaveCount(1)
        ->and(basename($kept[0], '.jsonl'))->toBe($all[0]['run'])
        ->and(file_get_contents($kept[0]))->toBe(file_get_contents(FlowRun::resultsPath()));
});

it('keeps a run kept file after the plugin deletes the results file, and the next run opens a new one', function () {
    helperSetup();
    flow('account.security', role: 'owner');
    $first = resultRows()[0]['run'];

    @unlink(FlowRun::resultsPath()); // what pest-plugin-browser does at the next run start
    flow('account.security', role: 'solo');
    $second = resultRows()[0]['run'];

    expect($second)->not->toBe($first)
        ->and(is_file(FlowRun::keptRunsDir()."/{$first}.jsonl"))->toBeTrue()
        ->and(is_file(FlowRun::keptRunsDir()."/{$second}.jsonl"))->toBeTrue()
        ->and(flowRows(FlowRun::keptRunsDir()."/{$first}.jsonl")[0]['role'])->toBe('owner');
});

it('keeps only the newest KEPT_RUNS kept files, ordered by run id', function () {
    helperSetup();
    @mkdir($dir = FlowRun::keptRunsDir(), 0775, true);

    // 22 older runs (run ids sort before any run opened now); mtimes are made NEWER than now on purpose,
    // so a prune by mtime would keep the wrong files.
    foreach (range(1, 22) as $i) {
        $f = sprintf('%s/20200101T0000%02dZ-00000000.jsonl', $dir, $i);
        file_put_contents($f, "{}\n");
        touch($f, time() + 1000);
    }

    flow('account.security', role: 'owner');

    $names = array_map(fn ($f) => basename($f, '.jsonl'), glob($dir.'/*.jsonl'));
    sort($names);

    expect($names)->toHaveCount(FlowRun::KEPT_RUNS)
        ->and($names[0])->toBe('20200101T000004Z-00000000')   // 1..3 pruned: 22 old + 1 new, keep 20
        ->and(end($names))->toBe(resultRows()[0]['run']);
});

it('opens only one run when the results file already holds rows written before run headers', function () {
    helperSetup();
    @mkdir(dirname(FlowRun::resultsPath()), 0775, true);
    file_put_contents(FlowRun::resultsPath(), json_encode(['flow' => 'x', 'outcome' => 'entered'])."\n");

    flow('account.security', role: 'owner');
    flow('account.security', role: 'solo');

    $headers = array_values(array_filter(resultRows(), fn (array $r) => ! isset($r['outcome'])));
    expect($headers)->toHaveCount(1)
        ->and(glob(FlowRun::keptRunsDir().'/*.jsonl'))->toHaveCount(1);
});

it('captures through the page and appends a captured row naming the page url', function () {
    helperSetup();

    $page = new FakeCapturePage('http://127.0.0.1:8123/settings/security');
    $returned = flow('account.security', role: 'owner')->capture($page);

    expect($returned)->toBe($page)
        ->and($page->shotFilename)->toBe('account.security--owner@1280.png');

    $rows = flowRows();
    expect($rows)->toHaveCount(2)
        ->and($rows[1]['outcome'])->toBe(FlowOutcome::Captured->value)
        ->and($rows[1]['url'])->toBe('http://127.0.0.1:8123/settings/security')
        ->and($rows[1]['capture'])->toBe('account.security--owner@1280.png')
        ->and($rows[1]['flow'])->toBe('account.security')
        ->and($rows[1]['role'])->toBe('owner')
        ->and($rows[1]['test'])->toBe($rows[0]['test'])
        // the entered row carries no url or capture
        ->and($rows[0]['url'])->toBeNull()
        ->and($rows[0]['capture'])->toBeNull();

    $kept = glob(FlowRun::keptRunsDir().'/*.jsonl');
    expect(flowRows($kept[0])[1]['url'])->toBe('http://127.0.0.1:8123/settings/security');
});

// ── validations: role, undeclared flow, reset trait ──────────────────────────────────────────────

it('refuses a role the declaration does not list', function () {
    helperSetup();
    flow('account.security', role: 'admin'); // declared roles are owner, solo
})->throws(InvalidArgumentException::class);

it('refuses a flow no package declares', function () {
    helperSetup();
    flow('nope.not-declared');
})->throws(InvalidArgumentException::class);

it('requires the host test case to use one of Laravel four reset traits', function () {
    // a class with no reset trait is refused; one with RefreshDatabase passes.
    expect(fn () => FlowRun::assertResetTrait(stdClass::class))->toThrow(InvalidArgumentException::class);

    // PHPUnit\TestCase::__construct requires a name; pass a dummy — we only need the class-string for the trait check.
    $withTrait = new class('flow-helper-reset-trait-probe') extends PHPUnit\Framework\TestCase
    {
        use RefreshDatabase;
    };
    FlowRun::assertResetTrait($withTrait::class);
    expect(true)->toBeTrue();
});
