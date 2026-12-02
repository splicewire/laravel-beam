<?php

namespace Splicewire\Beam\Particle\Mount;

use Closure;
use Illuminate\Routing\Router;
use Splicewire\Beam\Discovery\ResourceMountMap;
use Splicewire\Beam\Http\Particle\ParticleController;
use Splicewire\Beam\Particle\ParticleOperation;
use Splicewire\Beam\Particle\ParticleOperationRegistry;
use Splicewire\Beam\Particle\ParticleRelative;

/**
 * The fluent particle mount — the sanctioned front door behind `Particle::mount()`
 * (api-surface-coherence ticket 49, decided at [18 §D5]).
 *
 * ```php
 * Particle::mount('fragments')
 *     ->only(['index', 'store'])
 *     ->ops(true)                    // widens the SAME mount — not a second act
 *     ->relatives(true);
 * ```
 *
 * ## Opt-in is the one rule that does not bend
 *
 * `ops()` and `relatives()` mount **nothing** unless asked. A package that adds a `#[ParticleOp]` or
 * `#[ParticleRelative]` declaration can therefore never silently add routes to a host that did not
 * ask for them. Filter metadata and saved views are exposed through Frame resource routes.
 *
 * ## Registration is deferred to destruction, deliberately
 *
 * Nothing mounts until the builder is released — the same mechanism Laravel's own
 * `Illuminate\Routing\PendingResourceRegistration` uses, and for the same reason: `only()` has to be
 * knowable before the CRUD verbs are mounted. In practice a statement like the one above releases the
 * builder at its own semicolon, so routes land exactly where the call sits in the file and mount ORDER
 * is preserved against the macro spelling it replaces — which is what makes ticket 49's "route table
 * byte-identical" acceptance criterion true by construction. {@see register()} forces it early.
 *
 * ## ⚠️ What this front door does and does not enforce
 *
 * The charter for this class said the facade would kill bare mounting. **It closes half the hole, and
 * the measured half is worth naming precisely.** Two route-name collisions are on this map's record:
 *
 * - `laravel-beam-market`'s four review transitions (`3df956c`) — a real `Route::particleOps()` call
 *   whose DERIVED names (`{resourceKey}.op.{op}`) carried no owning namespace. A front door can see
 *   this one, because the name is the front door's own output.
 * - A hand-written duplicate `GET /api/v1/search` whose closure never served a request while its
 *   `->name('search')` still won the flat name table. **No front door can see this one.** It is
 *   `Route::get()`, not a particle mount, and deleting every particle macro in the estate would not
 *   have prevented it.
 *
 * So: bare mounting is **discouraged, not impossible**, and the thing that makes the collision class
 * impossible is a duplicate-route-name guard on the assembled table — not a builder. Recorded here
 * rather than in a ticket comment because the next session to reach for "make it a fatal" should read
 * it at the code.
 */
class PendingParticleMount
{
    protected array $options = [];

    /** @var array<int, array{0: array, 1: array}> queued op declarations, each with its own options */
    protected array $ops = [];

    /** @var array<int, array<int, string|ParticleRelative>|bool> queued relative-edge mounts */
    protected array $relatives = [];

    protected bool $registered = false;

    public function __construct(
        protected Router $router,
        protected ParticleMounter $mounter,
        protected string $uri,
        protected string $resourceKey,
    ) {}

    /**
     * Which of the five CRUD verbs to mount. Left unset, the declaration decides (`ParticleMounter::declaredVerbs()`);
     * `true` asks for all five whatever it says (the wildcard 07 §D2 accepted for the declared edge) and `false`
     * mounts none — an exposure whose whole surface is operations, or a parent that exists only to hang relatives off.
     */
    public function only(array|bool $verbs): static
    {
        $this->options['only'] = match ($verbs) {
            true => ['index', 'show', 'store', 'update', 'destroy'],
            false => [],
            default => $verbs,
        };

        return $this;
    }

    /** The route-name stem. Defaults to the resource key with `-` folded to `_`. */
    public function names(string $names): static
    {
        $this->options['names'] = $names;

        return $this;
    }

    /** Tag this resource and its mounted operations as belonging to a Frame realm. */
    public function inRealm(string $realm): static
    {
        $this->options['realm'] = $realm;

        return $this;
    }

    /** Constrain `{id}` — `'uuid'` is the only understood value; `null` leaves it unconstrained. */
    public function idConstraint(?string $constraint): static
    {
        $this->options['idConstraint'] = $constraint;

        return $this;
    }

    /** Route through a dedicated {@see ParticleController} subclass. */
    public function controller(string $controller): static
    {
        $this->options['controller'] = $controller;

        return $this;
    }

    /**
     * Opt OUT of the automatic per-resource hook-event catalog (api-surface-coherence 106).
     *
     * Mounted by default and UNGATED — see {@see ParticleMounter::resource()} for why this one does not
     * consult a registry. Opt out where the exposure genuinely has no
     * subscription story: a public or unauthenticated mount, say, where advertising an event vocabulary
     * to an anonymous caller is not wanted.
     */
    public function hookEvents(bool $hookEvents = true): static
    {
        $this->options['hookEvents'] = $hookEvents;

        return $this;
    }

    /**
     * Widen this mount with particle operations. **Off unless asked.**
     *
     * - `ops(true)` mounts every operation the {@see ParticleOperationRegistry} already holds for this
     *   resource key — the declaration-driven spelling, and the one that makes a host's route file stop
     *   restating what the `#[ParticleOp]` attributes already say.
     * - `ops([DownloadMedia::class, 'reorder', new ParticleOperation(…)])` mounts an explicit list, in
     *   the three forms {@see ParticleMounter::ops()} documents. A bare string is the one-op spelling.
     *
     * `$options` carries `method`, `idConstraint` and `name` through to each mounted op, exactly
     * as the `Route::particleOps()` spelling did (`streams` was reaped by particle-operation-surface 15 —
     * a Stream declares its event map through `output:`). The mount's own `names()` stem reaches every
     * op too, so an op under a relative edge is named off the edge rather than off the child's flat key.
     */
    public function ops(array|bool|string $ops = true, array $options = []): static
    {
        if ($ops === false) {
            return $this;
        }

        $this->ops[] = [is_string($ops) ? [$ops] : $ops, $options];

        return $this;
    }

    /**
     * Widen this mount with the DECLARED relative edges hanging off this resource. **Off unless asked.**
     *
     * ```php
     * Particle::mount('fragments')->relatives(true);                              // every declared edge
     * Particle::mount('fragments')->relatives([FragmentMediaRelative::class]);    // these
     * ```
     *
     * api-surface-coherence ticket 50. Ticket 49 declined to build this slot for a stated reason — a
     * relative edge had **no declaration site to read from** — so it shipped `Particle::relative(…)`, the
     * imperative verb that takes the edge's facts as arguments. 50 gives the edge a class, and this is
     * the slot 49 left.
     *
     * ⚠️ **This is the convenience spelling, not the general one.** An edge is a fact about a parent
     * RESOURCE KEY, and a parent need not be particle-mounted at all: the flagship's own `fragments` CRUD
     * is hand-written `Route::get()`/`Route::post()`, so there is no `Particle::mount('fragments')` for
     * this call to hang off. {@see ParticleMountManager::relatives()} is the general form; both run the
     * same {@see ParticleMounter::relatives()} body, so the two spellings cannot diverge.
     *
     * @param  array<int, string|ParticleRelative>|bool  $relatives
     */
    public function relatives(array|bool $relatives = true): static
    {
        if ($relatives === false) {
            return $this;
        }

        $this->relatives[] = $relatives;

        return $this;
    }

    /**
     * Mount now rather than at destruction. Returns nothing to chain onto on purpose — a builder that
     * has already fired is not a builder.
     */
    public function register(): void
    {
        if ($this->registered) {
            return;
        }

        $this->registered = true;

        if ($this->mounter->isInsideRelativeMount()) {
            // Auto catalogs belong to a resource mount. Relative-only resources keep their catalog;
            // explicit hookEvents(true) remains an intentional override.
            if (! isset($this->options['hookEvents'])
                && app(ResourceMountMap::class)->hasFlatMount($this->resourceKey)) {
                $this->options['hookEvents'] = false;
            }

            if (($this->options['hookEvents'] ?? false) === true) {
                $this->options['_relativeHookEventsExplicit'] = true;
            }

            if (! isset($this->options['names']) && ($prefix = $this->mounter->relativeNamePrefix()) !== null) {
                $this->options['names'] = $prefix.'.'.$this->resourceKey;
            }
        }

        // Declare every op first (registering inline objects and #[ParticleOp] classes), so each one's
        // subject is known before anything is routed.
        $subjectFree = [];
        $withSubject = [];

        foreach ($this->ops as [$declared, $options]) {
            $ops = $declared === true
                ? array_map(
                    fn (ParticleOperation $operation): string => $operation->name,
                    app(ParticleOperationRegistry::class)->forResource($this->resourceKey),
                )
                : $declared;

            // The stem is the mount's, not the op list's: `names()` names the CRUD, and the ops mounted
            // beside that CRUD take the same stem so a relative exposure and a flat one stay addressable
            // side by side (api-surface-coherence 51 §3, applied to ops by particle-operation-surface 15).
            if (isset($this->options['names']) && ! isset($options['names'])) {
                $options['names'] = $this->options['names'];
            }

            $options = array_replace($this->options, $options);

            foreach ($this->mounter->declare($this->resourceKey, $ops) as $name) {
                $emitted = $this->mounter->emittedCoordinates($this->router, $this->uri, $this->resourceKey, $name);

                if ($emitted === []) {
                    $subjectFree[] = [$name, $options];
                } else {
                    $withSubject[] = [$name, $options];
                }
            }
        }

        // ## A subject-free op is routed ABOVE the resource's routes (graph-operations 03, D6)
        //
        // It mounts at `{uri}/{name}`, the same slot shape as the resource's own `{uri}/{id}`, and
        // Laravel matches FIRST-REGISTERED: mounted after `show`, `GET {uri}/graph` answered `show` with
        // `id = "graph"` and the op's handler never ran. A nested name is the same hazard one level down
        // (`{uri}/graph/cycles` against a record op's `{uri}/{id}/cycles`), so subject-free ops go above
        // the record ops as well as the CRUD. Order only — no route name or URL changes.
        foreach ($subjectFree as [$name, $options]) {
            $this->mounter->op($this->router, $this->uri, $this->resourceKey, $name, $options);
        }

        $this->mounter->resource($this->router, $this->uri, $this->resourceKey, $this->options);

        foreach ($withSubject as [$name, $options]) {
            $this->mounter->op($this->router, $this->uri, $this->resourceKey, $name, $options);
        }

        // AFTER the resource's own CRUD and ops, which is the order the hand-written spelling produced:
        // `Particle::relative(…)` sat below the flat mount in the route file. Registration order is
        // route-matching order, so this is behaviour rather than tidiness.
        foreach ($this->relatives as $relatives) {
            $this->mounter->relatives($this->router, $this->resourceKey, $relatives);
        }
    }

    public function __destruct()
    {
        $this->register();
    }

    /**
     * Guard against the one shape a fluent builder cannot express: a mount that has to interleave with
     * hand-written routes between its own calls. Kept as a named affordance rather than left to a
     * caller reaching for `Route::` mid-chain.
     */
    public function then(Closure $callback): void
    {
        $this->register();

        $callback($this->router);
    }
}
