<?php

namespace Splicewire\Beam\Frame;

use Illuminate\Routing\Route;
use Rushing\Popcorn\Registries\Authorizer;
use Rushing\Popcorn\Registries\Gated;
use Rushing\Popcorn\Registries\RecordsRegistrants;
use Rushing\Popcorn\Registries\Registry;
use Rushing\Popcorn\Registries\RegistryKey;
use Schemastud\Frame\Contracts\ResourceRegistry;
use Schemastud\Frame\Http\Controllers\FrameManifestController;
use Schemastud\Frame\Registry\CompositeResourceRegistry;
use Schemastud\Frame\Registry\ResourceDefinition;
use Splicewire\Beam\Particle\ParticleResourceRegistry;

/**
 * The genuinely stateless bridge from {@see ParticleResourceRegistry} to Frame's agnostic
 * {@see ResourceRegistry} port. Exists ONLY because PHP has no method overloading: this class'
 * `get(): ParticleResource` (REST tier, every existing caller depends on that exact signature) and the
 * port's required `get(): ResourceDefinition` can't both be named `get()` on one class — so this is the
 * one-line-per-method forwarder that lets both shapes exist without either compromising.
 *
 * No storage, no logic, no state of its own — every call passes straight through to
 * {@see ParticleResourceRegistry::hasReadableResource()}/{@see ParticleResourceRegistry::definition()}/
 * {@see ParticleResourceRegistry::definitions()}. Replaces the retired `AdminResourceRegistry`, which
 * carried its OWN parallel `$declarations` store (the thing that made a resource need registering twice —
 * once here, once there); this adapter carries nothing.
 *
 * Named `Adapter`, not `Port`, per ADR-0213 — which this docblock had already argued for two releases
 * before the class was renamed to match it: the port is `ResourceRegistry`, and this is what plugs in.
 *
 * ## The seven kernel methods, and why they forward RAW
 *
 * Frame's port now extends `Rushing\Popcorn\Registries\Registry` (registry-kernel 34 D4), so this class
 * owes the kernel contract as well as the port's sugar. Both halves stay one-line forwards, and the
 * split between them is the whole reason the port declares `Registry<mixed>` rather than
 * `Registry<ResourceDefinition>`:
 *
 * - The **kernel** half is the STORE — `beam.particle.resources`, whose entries are `ParticleResource`
 *   declarations. `resolve()` hands back what is stored, exactly as it does when beam's own registry is
 *   read directly; two objects answering one key must not disagree about what is under it.
 * - The **port** half is the PROJECTION — `get()`/`find()` resolve typed declarations through `definition()`;
 *   `all()` uses the current realm's typed access population only while Frame builds a realm manifest;
 *   incidental enumeration and navigation remain the presentation-only `definitions()` projection.
 *   Direct access projection and navigation enumeration are deliberately separate.
 *
 * So this class declares **no `#[IsRegistry]`**. It owns no keyspace: every entry it can answer for is
 * already addressable at `beam.particle.resources`, and a second root over the same entries would be
 * two registries claiming one set of keys — the root collision the attribute exists to make
 * detectable, manufactured on purpose.
 *
 * ## ⚠️ …and the LAST sentence of that paragraph was wrong, which is registry-kernel 77
 *
 * It used to end: *"at a beam host that root simply stands empty, which is the honest reading — beam's
 * resources are beam's."* Measured at `~/Herd/splicewire-app`, `frame.resources` stood at **0** while
 * this adapter answered for **53**, and `ownerOf('frame.resources') === app(port)` was **false** — the
 * root was not reporting *"nothing here"*, it was reporting *"ask somewhere else"*, and the index
 * cannot tell those two apart. It only read as honest to someone who had found this docblock.
 *
 * The reasoning above is still right about what it was choosing between — adapter-declares-a-root vs
 * adapter-declares-nothing — and it never considered the third shape, under which its own objection
 * dissolves. {@see CompositeResourceRegistry} makes `frame.resources` an
 * INDEX whose entries are resource REGISTRIES, so `frame.resources.beam` names *this object* and
 * collides with no resource key at all. Beam therefore still declares no root, and instead ATTACHES
 * itself as a member from `BeamServiceProvider` — which is why the `alias()` that used to sit under
 * this class's `singleton()` is gone.
 *
 * **The projection separates typed availability from presentation.** The index ROUTES; this class
 * PROJECTS. A DTO-less operation subject is still `has() === false` here and `true` through
 * {@see unfiltered()}, read directly or through the index. A typed resource may resolve without gaining
 * navigation metadata; `FrameResourcesIndexMembershipTest` pins both paths.
 */
class ParticleResourceRegistryAdapter implements Gated, RecordsRegistrants, ResourceRegistry
{
    public function __construct(private ParticleResourceRegistry $registry) {}

    /**
     * Whether `$key` has a typed read declaration that can be projected as a Frame resource. A DTO-less
     * operation subject exists in the store but has no Frame resource projection; navigation metadata is
     * not required for direct access, and there is no REST-only opt-out: every readable resource is
     * addressable, and the read policy decides who may read it (see {@see
     * ParticleResourceRegistry::hasAddressableResource()}). An unlabelled typed resource is addressable
     * but not navigable.
     */
    public function has(RegistryKey|string $key): bool
    {
        return $this->registry->hasAddressableResource((string) $key);
    }

    public function register(RegistryKey|string $key, mixed $entry = null, ?string $by = null, ?string $ability = null): static
    {
        $this->registry->register($key, $entry, $by, $ability);

        return $this;
    }

    public function resolve(RegistryKey|string $key): mixed
    {
        return $this->registry->resolve($key);
    }

    public function tryResolve(RegistryKey|string $key): mixed
    {
        return $this->registry->tryResolve($key);
    }

    /** @return list<mixed> */
    public function matches(RegistryKey|string $key): array
    {
        return $this->registry->matches($key);
    }

    /** @return list<RegistryKey> */
    public function keys(): array
    {
        return $this->registry->keys();
    }

    /**
     * {@see RecordsRegistrants}: who registered the visible entry at `$key`, read back through the
     * composed store that recorded it. Filtered exactly like {@see has()}, so a hidden entry answers
     * null, the same as an absent one. A key that cannot be parsed answers null too.
     */
    public function registrantOf(RegistryKey|string $key): ?string
    {
        return $this->registry->registrantOf($key);
    }

    /** {@see RecordsRegistrants}: every visible key registered by `$registrant`, in registration order. */
    public function keysBy(string $registrant): array
    {
        return $this->registry->keysBy($registrant);
    }

    public function unfiltered(): Registry
    {
        return $this->registry->unfiltered();
    }

    public function authorizeWith(?Authorizer $authorizer): static
    {
        $this->registry->authorizeWith($authorizer);

        return $this;
    }

    public function get(string $key): ResourceDefinition
    {
        return $this->registry->definition($key);
    }

    /**
     * The nullable twin the port gained with the kernel (registry-kernel 38). `definition()` throws
     * `InvalidArgumentException` for BOTH an unknown key and a DTO-less operation subject, and `get()` keeps
     * that unchanged; this half answers `null` for either, which is what a caller holding a key it took
     * off a URL wants.
     */
    public function find(string $key): ?ResourceDefinition
    {
        return $this->registry->hasAddressableResource($key)
            ? $this->registry->definition($key)
            : null;
    }

    /**
     * @return list<ResourceDefinition>
     */
    public function all(): array
    {
        // A mounted realm is part of the manifest's route contract. Include typed, unpresented resources
        // in that realm so Frame can discover them; FrameManifestController's ResourceAccessGate still
        // filters by the current actor. Unscoped manifests retain the presentation-only catalog.
        $route = request()->route();
        $isManifest = $route instanceof Route
            && is_a($route->getControllerClass(), FrameManifestController::class, true);
        $realm = $isManifest ? $route->parameter('realm') : null;
        $realm = is_string($realm) && $realm !== '' ? $realm : null;

        return $this->registry->accessDefinitions($realm);
    }
}
