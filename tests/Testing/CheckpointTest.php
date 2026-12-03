<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\SkippedWithMessageException;
use Rushing\Popcorn\Registries\Registrant;
use Splicewire\Beam\Conformance\BeamManifest;
use Splicewire\Beam\Flows\DeclaresFlows;
use Splicewire\Beam\Flows\FlowCatalog;
use Splicewire\Beam\Flows\FlowDeclaration;
use Splicewire\Beam\Flows\Gates\AlwaysOn;
use Splicewire\Beam\Flows\ListsFlows;
use Splicewire\Beam\Seed\BeamSeedManifest;
use Splicewire\Beam\Testing\CheckpointEstablisher;
use Splicewire\Beam\Testing\CheckpointSubject;
use Splicewire\Beam\Testing\FlowOutcome;
use Splicewire\Beam\Testing\FlowRun;
use Splicewire\Beam\Testing\FlowScreenshot;
use Splicewire\Beam\Tests\Fixtures\Checkpoints\CheckpointLog;
use Splicewire\Beam\Tests\Fixtures\Checkpoints\ChildOfAbsentPoint;
use Splicewire\Beam\Tests\Fixtures\Checkpoints\ChildPoint;
use Splicewire\Beam\Tests\Fixtures\Checkpoints\CycleA;
use Splicewire\Beam\Tests\Fixtures\Checkpoints\DeclaredAbsentPoint;
use Splicewire\Beam\Tests\Fixtures\Checkpoints\GatedPoint;
use Splicewire\Beam\Tests\Fixtures\Checkpoints\GatedSeeder;
use Splicewire\Beam\Tests\Fixtures\Checkpoints\HostRootPoint;
use Splicewire\Beam\Tests\Fixtures\Checkpoints\MissingSeederPoint;
use Splicewire\Beam\Tests\Fixtures\Checkpoints\NotACheckpoint;
use Splicewire\Beam\Tests\Fixtures\Checkpoints\NullSubjectPoint;
use Splicewire\Beam\Tests\Fixtures\Checkpoints\OrphanPoint;
use Splicewire\Beam\Tests\Fixtures\Checkpoints\RootPoint;
use Splicewire\Beam\Tests\TestCase;

use function Splicewire\Beam\Testing\flow;

require_once __DIR__.'/../Fixtures/Checkpoints/CheckpointFixtures.php';

uses(TestCase::class, RefreshDatabase::class);

/*
 * browser-journeys 16: beam's Checkpoint contract (ticket 04 R1-R9) and the flow helper's establish step.
 * Seeders log their runs instead of writing tables, so order and once-each are read directly.
 */

class CheckpointFixtureFlows implements DeclaresFlows
{
    use ListsFlows;

    public static function flows(): array
    {
        return [
            new FlowDeclaration('fixture.settled', 'Settled', [], AlwaysOn::class, ChildPoint::class, ['owner']),
            new FlowDeclaration('fixture.guest', 'Guest on a checkpoint', [], AlwaysOn::class, RootPoint::class, []),
            new FlowDeclaration('fixture.absent', 'Absent here', [], AlwaysOn::class, DeclaredAbsentPoint::class, ['owner']),
            new FlowDeclaration('fixture.no-subject', 'No subject', [], AlwaysOn::class, NullSubjectPoint::class, ['owner']),
            new FlowDeclaration('fixture.too-wide', 'Roles wider than the checkpoint', [], AlwaysOn::class, ChildPoint::class, ['owner', 'member']),
            new FlowDeclaration('fixture.plain', 'No checkpoint', [], AlwaysOn::class, null, ['owner']),
        ];
    }
}

beforeEach(function () {
    CheckpointLog::$ran = [];
    config(['fixture.absent_because' => null]);
    @unlink(FlowRun::resultsPath());
});

afterEach(fn () => @unlink(FlowRun::resultsPath()));

function checkpoints(): CheckpointEstablisher
{
    return app(CheckpointEstablisher::class);
}

function checkpointFlows(string $manifestBody = ''): void
{
    $catalog = app(FlowCatalog::class);
    Registrant::scoped('fixture/checkpoints', fn () => $catalog->declare(CheckpointFixtureFlows::class));
    app()->instance(BeamManifest::class, BeamManifest::parse("---\n{$manifestBody}\n---\n# h\n"));
}

/** @return list<array<string, mixed>> */
/** The flow rows of the run, without the run header {@see FlowRun::appendRow()} writes first (browser-journeys 35). */
function checkpointRows(): array
{
    return array_values(array_filter(array_map(
        fn (string $l) => json_decode($l, true),
        array_filter(explode("\n", (string) @file_get_contents(FlowRun::resultsPath())))
    ), fn (mixed $r) => is_array($r) && isset($r['outcome'])));
}

// ── applicability (R7, plus 16's ChecksApplicability) ────────────────────────────────────────────

it('reads a checkpoint whose classes exist and whose seeders have no gate as applicable', function () {
    expect(checkpoints()->absence(RootPoint::class))->toBeNull()
        ->and(checkpoints()->absence(ChildPoint::class))->toBeNull();
});

it('names a missing parent class as the gap', function () {
    expect(checkpoints()->absence(OrphanPoint::class))
        ->toBe('fixture.orphan needs Splicewire\Absent\Testing\MissingParent');
});

it('names a missing checkpoint class as the gap', function () {
    expect(checkpoints()->absence('Splicewire\Absent\Testing\Gone'))
        ->toBe('Splicewire\Absent\Testing\Gone needs Splicewire\Absent\Testing\Gone');
});

it('names a missing seeder class as the gap', function () {
    expect(checkpoints()->absence(MissingSeederPoint::class))
        ->toBe('fixture.missing-seeder needs Splicewire\Absent\Database\Seeders\NoSuchSeeder');
});

it('names an off seed-step gate, and reads the checkpoint applicable once the gate is on', function () {
    app(BeamSeedManifest::class)->register('fixture/gated', GatedSeeder::class, configGate: 'fixture.seed_gate');

    config(['fixture.seed_gate' => false]);
    expect(checkpoints()->absence(GatedPoint::class))->toBe('fixture.gated needs fixture.seed_gate');

    config(['fixture.seed_gate' => true]);
    expect(checkpoints()->absence(GatedPoint::class))->toBeNull();
});

it('names the fact a ChecksApplicability checkpoint declares, even when R7 alone would apply', function () {
    expect(checkpoints()->absence(DeclaredAbsentPoint::class))->toBeNull();

    config(['fixture.absent_because' => "the teams estate (register_migrations is 'absent')"]);

    expect(checkpoints()->absence(DeclaredAbsentPoint::class))
        ->toBe("fixture.declared-absent needs the teams estate (register_migrations is 'absent')")
        // the parent's absence makes the child absent, named at the parent
        ->and(checkpoints()->absence(ChildOfAbsentPoint::class))
        ->toBe("fixture.declared-absent needs the teams estate (register_migrations is 'absent')");
});

it('throws on a buildsOn cycle', function () {
    checkpoints()->absence(CycleA::class);
})->throws(LogicException::class, 'checkpoint cycle');

it('refuses a class that does not implement Checkpoint', function () {
    checkpoints()->absence(NotACheckpoint::class);
})->throws(InvalidArgumentException::class, 'does not implement');

// ── establishing (R2, R4, R5, R8) ────────────────────────────────────────────────────────────────

it('seeds the chain from the root, each seeder once, and returns the role subject', function () {
    $subject = checkpoints()->establish(ChildPoint::class, 'owner');

    expect(CheckpointLog::$ran)->toBe(['root', 'child'])
        ->and($subject)->toBeInstanceOf(CheckpointSubject::class)
        ->and($subject->role)->toBe('owner')
        ->and($subject->signInUrl)->toBe('https://fixture.test/signed/owner?signature=x');
});

it('seeds and returns no subject for a guest establish', function () {
    expect(checkpoints()->establish(RootPoint::class, null))->toBeNull()
        ->and(CheckpointLog::$ran)->toBe(['root']);
});

it('refuses a role the checkpoint does not list, before seeding', function () {
    expect(fn () => checkpoints()->establish(ChildPoint::class, 'member'))
        ->toThrow(InvalidArgumentException::class, "cannot sign in role 'member'");
    expect(CheckpointLog::$ran)->toBe([]);
});

it('resolves through the container, so a host binding replaces the package checkpoint', function () {
    app()->bind(RootPoint::class, HostRootPoint::class);

    $subject = checkpoints()->establish(RootPoint::class, 'owner');

    expect($subject->signInUrl)->toBe('https://host.test/sign-in')
        ->and(CheckpointLog::$ran)->toBe([]); // the host's checkpoint names no seeders
});

it('requires a flow declaration roles to be a subset of its checkpoint roles', function () {
    $wide = new FlowDeclaration('fixture.too-wide', 'x', [], AlwaysOn::class, ChildPoint::class, ['owner', 'member']);
    $fits = new FlowDeclaration('fixture.fits', 'x', [], AlwaysOn::class, RootPoint::class, ['owner', 'member']);
    $none = new FlowDeclaration('fixture.none', 'x', [], AlwaysOn::class, null, ['anyone']);

    expect(fn () => checkpoints()->assertCoversRoles($wide))
        ->toThrow(InvalidArgumentException::class, "flow 'fixture.too-wide' declares role(s) member");

    checkpoints()->assertCoversRoles($fits);
    checkpoints()->assertCoversRoles($none);
});

it('keeps the signed URL out of debug output', function () {
    $subject = new CheckpointSubject('owner', 7, 'https://fixture.test/signed/owner?signature=secret');

    expect(print_r($subject, true))->not->toContain('signature=secret')
        ->and(print_r($subject, true))->toContain('[signed URL withheld]');
});

// ── through flow() ──────────────────────────────────────────────────────────────────────────────

it('establishes the declared checkpoint before the test body and hands back the sign-in', function () {
    checkpointFlows();

    $flow = flow('fixture.settled', role: 'owner');

    expect($flow)->toBeInstanceOf(FlowScreenshot::class)
        ->and($flow->name())->toBe('fixture.settled--owner@1280.png')
        ->and($flow->signIn())->toBe('https://fixture.test/signed/owner?signature=x')
        ->and(CheckpointLog::$ran)->toBe(['root', 'child'])
        ->and(checkpointRows()[0]['outcome'])->toBe(FlowOutcome::Entered->value);
});

it('seeds a guest flow checkpoint and has no sign-in to hand back', function () {
    checkpointFlows();

    $flow = flow('fixture.guest');

    expect(CheckpointLog::$ran)->toBe(['root'])
        ->and(fn () => $flow->signIn())->toThrow(LogicException::class, 'established no checkpoint subject');
});

it('skips a flow whose checkpoint is not applicable as structurally absent, seeding nothing', function () {
    checkpointFlows();
    config(['fixture.absent_because' => 'the teams estate']);

    $skip = null;
    try {
        flow('fixture.absent', role: 'owner');
    } catch (SkippedWithMessageException $e) {
        $skip = $e->getMessage();
    }

    expect($skip)->toBe('structurally absent: fixture.declared-absent needs the teams estate')
        ->and(CheckpointLog::$ran)->toBe([])
        ->and(checkpointRows()[0]['outcome'])->toBe(FlowOutcome::SkippedAbsent->value)
        ->and(checkpointRows()[0]['reason'])->toBe('structurally absent: fixture.declared-absent needs the teams estate');
});

it('lets a covering Deviation win over checkpoint applicability, seeding nothing', function () {
    checkpointFlows(<<<'YAML'
deviations:
  - branch: fixture
    status: partial
    flows: [settled]
    note: not in this brand
YAML);

    $skip = null;
    try {
        flow('fixture.settled', role: 'owner');
    } catch (SkippedWithMessageException $e) {
        $skip = $e->getMessage();
    }

    expect($skip)->toBe('not in this brand')
        ->and(CheckpointLog::$ran)->toBe([])
        ->and(checkpointRows()[0]['outcome'])->toBe(FlowOutcome::SkippedDeviation->value);
});

it('fails, never skips, when an applicable checkpoint yields no subject', function () {
    checkpointFlows();

    flow('fixture.no-subject', role: 'owner');
})->throws(AssertionFailedError::class, 'established no subject for role owner');

it('refuses a flow whose roles its checkpoint cannot cover', function () {
    checkpointFlows();

    flow('fixture.too-wide', role: 'owner');
})->throws(InvalidArgumentException::class, 'declares role(s) member');

it('leaves a flow with no checkpoint as it was: no seeding, no subject', function () {
    checkpointFlows();

    $flow = flow('fixture.plain', role: 'owner');

    expect($flow->subject)->toBeNull()
        ->and(CheckpointLog::$ran)->toBe([]);
});
