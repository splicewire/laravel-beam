<?php

namespace Splicewire\Beam\Tests\Fixtures\Checkpoints;

use Illuminate\Database\Seeder;
use Splicewire\Beam\Testing\Checkpoint;
use Splicewire\Beam\Testing\CheckpointSubject;
use Splicewire\Beam\Testing\ChecksApplicability;

/*
 * Checkpoint fixtures for tests/Testing/CheckpointTest.php (browser-journeys 16). Several classes in one
 * file, loaded with require_once by that test: they are not PSR-4 autoloaded. Seeders record their runs in
 * CheckpointLog rather than writing tables, so the order and the once-each rule are directly observable.
 */

final class CheckpointLog
{
    /** @var list<string> */
    public static array $ran = [];
}

class RootSeeder extends Seeder
{
    public function run(): void
    {
        CheckpointLog::$ran[] = 'root';
    }
}

class ChildSeeder extends Seeder
{
    public function run(): void
    {
        CheckpointLog::$ran[] = 'child';
    }
}

class GatedSeeder extends Seeder
{
    public function run(): void
    {
        CheckpointLog::$ran[] = 'gated';
    }
}

abstract class FixturePoint implements Checkpoint
{
    public function buildsOn(): ?string
    {
        return null;
    }

    public function seeders(): array
    {
        return [];
    }

    public function roles(): array
    {
        return ['owner', 'member'];
    }

    public function subject(string $role): ?CheckpointSubject
    {
        return new CheckpointSubject($role, "{$role}-key", "https://fixture.test/signed/{$role}?signature=x");
    }
}

final class RootPoint extends FixturePoint
{
    public function key(): string
    {
        return 'fixture.root';
    }

    public function seeders(): array
    {
        return [RootSeeder::class];
    }
}

/** Builds on RootPoint and repeats its seeder, which must still run once. */
final class ChildPoint extends FixturePoint
{
    public function key(): string
    {
        return 'fixture.child';
    }

    public function buildsOn(): ?string
    {
        return RootPoint::class;
    }

    public function seeders(): array
    {
        return [RootSeeder::class, ChildSeeder::class];
    }

    public function roles(): array
    {
        return ['owner'];
    }
}

final class GatedPoint extends FixturePoint
{
    public function key(): string
    {
        return 'fixture.gated';
    }

    public function seeders(): array
    {
        return [GatedSeeder::class];
    }
}

/** Its parent's package is not installed. */
final class OrphanPoint extends FixturePoint
{
    public function key(): string
    {
        return 'fixture.orphan';
    }

    public function buildsOn(): ?string
    {
        return 'Splicewire\Absent\Testing\MissingParent';
    }
}

final class MissingSeederPoint extends FixturePoint
{
    public function key(): string
    {
        return 'fixture.missing-seeder';
    }

    public function seeders(): array
    {
        return ['Splicewire\Absent\Database\Seeders\NoSuchSeeder'];
    }
}

/** Applicable by R7's three facts; absent by the fact it declares (config `fixture.absent_because`). */
final class DeclaredAbsentPoint extends FixturePoint implements ChecksApplicability
{
    public function key(): string
    {
        return 'fixture.declared-absent';
    }

    public function absentBecause(): ?string
    {
        $why = config('fixture.absent_because');

        return is_string($why) ? $why : null;
    }
}

/** Builds on a parent that declares itself absent: the child is absent too. */
final class ChildOfAbsentPoint extends FixturePoint
{
    public function key(): string
    {
        return 'fixture.child-of-absent';
    }

    public function buildsOn(): ?string
    {
        return DeclaredAbsentPoint::class;
    }
}

final class NullSubjectPoint extends FixturePoint
{
    public function key(): string
    {
        return 'fixture.null-subject';
    }

    public function subject(string $role): ?CheckpointSubject
    {
        return null;
    }
}

final class CycleA extends FixturePoint
{
    public function key(): string
    {
        return 'fixture.cycle-a';
    }

    public function buildsOn(): ?string
    {
        return CycleB::class;
    }
}

final class CycleB extends FixturePoint
{
    public function key(): string
    {
        return 'fixture.cycle-b';
    }

    public function buildsOn(): ?string
    {
        return CycleA::class;
    }
}

/** A host's own sign-in, bound over the package's RootPoint (ticket 04 R5). */
final class HostRootPoint extends FixturePoint
{
    public function key(): string
    {
        return 'fixture.root';
    }

    public function subject(string $role): ?CheckpointSubject
    {
        return new CheckpointSubject($role, 'host-key', 'https://host.test/sign-in');
    }
}

final class NotACheckpoint {}
