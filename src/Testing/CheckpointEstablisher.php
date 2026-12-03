<?php

namespace Splicewire\Beam\Testing;

use Illuminate\Support\Facades\Artisan;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Splicewire\Beam\Flows\FlowDeclaration;
use Splicewire\Beam\Seed\BeamSeedManifest;

/**
 * Applicability and establishment for a {@see Checkpoint} (browser-journeys 04 R2, R4, R7, R8; built by 16).
 * The {@see FlowRun} behind {@see flow()} drives it; a package's own suite can call it directly.
 *
 * Applicability is worked out from facts that already exist. A checkpoint is applicable when
 *  1. every class it names exists (itself, its parent, its seeders);
 *  2. every seeder registered as a `beam.seed.steps` step has a truthy config gate;
 *  3. it implements {@see ChecksApplicability} and that names nothing missing; and
 *  4. its parent is applicable.
 * Otherwise {@see absence()} names what is missing. Nothing is thrown, installed or migrated. Item 3 is
 * browser-journeys 16's disclosed deviation from ticket 04 R7, which ruled items 1, 2 and 4 only.
 *
 * Establishing walks the {@see Checkpoint::buildsOn()} chain from the root and runs each seeder once, through
 * `db:seed --class`. A cycle is a coding error and the only thing establishing throws for the chain itself.
 */
final class CheckpointEstablisher
{
    public function __construct(private readonly BeamSeedManifest $seeds) {}

    /**
     * Null when the checkpoint is applicable here; otherwise `<key> needs <class | gate key | fact>`, naming
     * the first gap from the root of the chain.
     *
     * @param  class-string<Checkpoint>  $class
     */
    public function absence(string $class): ?string
    {
        $chain = [];
        $child = null;

        foreach ($this->walk($class) as $current) {
            if (! class_exists($current)) {
                return ($child?->key() ?? $current)." needs {$current}";
            }

            $chain[] = $child = $this->resolve($current);
        }

        foreach (array_reverse($chain) as $checkpoint) {
            if (($gap = $this->gapIn($checkpoint)) !== null) {
                return "{$checkpoint->key()} needs {$gap}";
            }
        }

        return null;
    }

    /**
     * Seed the chain root first, each seeder once, then return the sign-in for `$role` (null for a guest flow,
     * which asks for none). Call only on an applicable checkpoint. A role the checkpoint does not list throws.
     * A `null` subject is returned as `null` for the caller to fail on.
     *
     * @param  class-string<Checkpoint>  $class
     */
    public function establish(string $class, ?string $role): ?CheckpointSubject
    {
        $chain = $this->chain($class);
        $checkpoint = $chain[array_key_last($chain)];

        if ($role !== null && ! in_array($role, $checkpoint->roles(), true)) {
            throw new InvalidArgumentException(
                "checkpoint {$checkpoint->key()} cannot sign in role '{$role}' (it lists: ".implode(', ', $checkpoint->roles()).').'
            );
        }

        foreach ($this->seedersOf($chain) as $seeder) {
            $code = Artisan::call('db:seed', ['--class' => $seeder]);

            if ($code !== 0) {
                throw new RuntimeException("checkpoint {$checkpoint->key()}: db:seed --class={$seeder} exited {$code}.");
            }
        }

        return $role === null ? null : $checkpoint->subject($role);
    }

    /**
     * The flow's declared roles must be a subset of its checkpoint's roles (ticket 04 R4; inherited from
     * ticket 08 by 16). Checks nothing for a flow with no checkpoint. The checkpoint must be resolvable.
     */
    public function assertCoversRoles(FlowDeclaration $declaration): void
    {
        if ($declaration->checkpoint === null) {
            return;
        }

        $checkpoint = $this->resolve($declaration->checkpoint);
        $missing = array_values(array_diff($declaration->roles, $checkpoint->roles()));

        if ($missing !== []) {
            throw new InvalidArgumentException(
                "flow '{$declaration->key}' declares role(s) ".implode(', ', $missing).
                " that its checkpoint {$checkpoint->key()} cannot sign in (it lists: ".implode(', ', $checkpoint->roles()).').'
            );
        }
    }

    /**
     * The chain as resolved checkpoints, root first.
     *
     * @param  class-string<Checkpoint>  $class
     * @return non-empty-list<Checkpoint>
     */
    public function chain(string $class): array
    {
        return array_reverse(array_map(fn (string $c): Checkpoint => $this->resolve($c), $this->walk($class)));
    }

    /**
     * Class-strings from `$class` up to the root, leaf first, stopping at a class that does not exist (which
     * {@see absence()} reports). Throws on a cycle.
     *
     * @return non-empty-list<string>
     */
    private function walk(string $class): array
    {
        $walk = [];
        $current = $class;

        while ($current !== null) {
            if (in_array($current, $walk, true)) {
                throw new LogicException('checkpoint cycle: '.implode(' → ', [...$walk, $current]));
            }

            $walk[] = $current;

            if (! class_exists($current)) {
                break;
            }

            $current = $this->resolve($current)->buildsOn();
        }

        return $walk;
    }

    /** Through the container, so a host's binding to the package's class wins (ticket 04 R5). */
    private function resolve(string $class): Checkpoint
    {
        $checkpoint = app($class);

        if (! $checkpoint instanceof Checkpoint) {
            throw new InvalidArgumentException("{$class} is named as a checkpoint but does not implement ".Checkpoint::class.'.');
        }

        return $checkpoint;
    }

    /** What this one checkpoint lacks, ignoring its parent: a seeder class, an off seed-step gate, or a declared fact. */
    private function gapIn(Checkpoint $checkpoint): ?string
    {
        foreach ($checkpoint->seeders() as $seeder) {
            if (! class_exists($seeder)) {
                return $seeder;
            }

            foreach ($this->seeds->steps() as $step) {
                if ($step->seeder === $seeder && $step->configGate !== null && ! config($step->configGate)) {
                    return $step->configGate;
                }
            }
        }

        return $checkpoint instanceof ChecksApplicability ? $checkpoint->absentBecause() : null;
    }

    /**
     * Every seeder in the chain once, root first, in each checkpoint's order.
     *
     * @param  list<Checkpoint>  $chain
     * @return list<string>
     */
    private function seedersOf(array $chain): array
    {
        $seeders = [];

        foreach ($chain as $checkpoint) {
            foreach ($checkpoint->seeders() as $seeder) {
                if (! in_array($seeder, $seeders, true)) {
                    $seeders[] = $seeder;
                }
            }
        }

        return $seeders;
    }
}
