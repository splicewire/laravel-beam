<?php

namespace Splicewire\Beam\Testing;

/**
 * A named starting state a shipped browser test branches from (browser-journeys 04, built by 16).
 *
 * The promise is: *on an empty, migrated host, establishing produces this state.* A checkpoint is a final
 * class in the owning package's testing namespace (in its production autoload). A flow declaration names
 * it by class-string ({@see \Splicewire\Beam\Flows\FlowDeclaration::$checkpoint}). There is no registry.
 * Name the class for the state, not for its seeder (`DemoTeam`, not `DemoTeamSeederCheckpoint`).
 *
 * The {@see flow()} helper establishes it through {@see CheckpointEstablisher}: refuse without a reset
 * trait, then skip as structurally absent when it is not applicable here, then run the seeders from the
 * root of the {@see buildsOn()} chain, then ask {@see subject()} for the test's role and fail on `null`.
 * Re-running a seeder over dirty state is never relied on: the host test case's reset returns the database
 * to empty between tests (ticket 04 R9).
 *
 * Instances resolve through the container, so a host that signs in differently binds its own implementation
 * to the package's class (ticket 04 R5). Establishing never migrates, publishes or changes an estate gate.
 * A checkpoint never fixes a tenant id (R3), and its seeders write no files.
 *
 * A checkpoint that needs a host fact beyond these three (its classes exist, its seed-step gates are on, its
 * parent applies) to be applicable also implements {@see ChecksApplicability}.
 */
interface Checkpoint
{
    /** Stable kebab key for reports, e.g. `accounts.demo-team`. */
    public function key(): string;

    /**
     * The one parent established first, or null for a root. A cycle is a coding error and throws. A parent in
     * another package needs that package `require`d, else this checkpoint is not applicable (R8).
     *
     * @return class-string<Checkpoint>|null
     */
    public function buildsOn(): ?string;

    /**
     * Run once each per establish, through `db:seed --class`, the way `splicewire:beam:seed` runs a step (R2).
     *
     * @return list<class-string<\Illuminate\Database\Seeder>>
     */
    public function seeders(): array;

    /**
     * The demo role keys this checkpoint can sign in. A flow's declared roles must be a subset (R4).
     *
     * @return list<string>
     */
    public function roles(): array;

    /**
     * The sign-in for one role, minted inside the test after the browser server boots. `null` on an
     * applicable checkpoint fails the establish ("established no subject for role R"); it is never skipped.
     */
    public function subject(string $role): ?CheckpointSubject;
}
