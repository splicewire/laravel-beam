<?php

namespace Splicewire\Beam\Particle\Attributes;

use Closure;
use InvalidArgumentException;
use ReflectionClass;
use Rushing\Popcorn\Discovery\AttributedClassScanner;
use Rushing\Popcorn\Registries\Registrant;
use Splicewire\Beam\BeamServiceProvider;
use Splicewire\Beam\Particle\ParticleOperation as ParticleOperationRuntime;
use Splicewire\Beam\Particle\ParticleOperationRegistry;
use Splicewire\Beam\Particle\ParticleRelative as ParticleRelativeRuntime;
use Splicewire\Beam\Particle\ParticleRelativeRegistry;
use Splicewire\Beam\Particle\ParticleResource as ParticleResourceRuntime;
use Splicewire\Beam\Particle\ParticleResourceRegistry;

/**
 * The reflect→register machinery behind {@see ParticleResource}/{@see ParticleOp} — the attribute twin of
 * the imperative `$registry->register(...)` provider block. It mirrors {@see ParticleResourceRegistry::registerClass()}
 * (the `#[ParticleResource]` discovery) for the REST/op registries specifically.
 *
 * Because attributes cannot carry closures, the runtime `ParticleResource`/`ParticleOperation`'s closures
 * are resolved by CONVENTION from `public static` methods on the annotated class (see the attribute
 * docblocks for the exact signatures). Present methods are wrapped with {@see Closure::fromCallable} and
 * fed into the runtime object; absent ones leave the corresponding hook null.
 *
 * Discovery is idempotent: re-scanning re-registers by key (last-wins), never duplicates.
 */
class AttributedParticleDiscovery
{
    public function __construct(
        private ParticleResourceRegistry $resources,
        private ParticleOperationRegistry $operations,
        private ?ParticleRelativeRegistry $relatives = null,
    ) {}

    /**
     * The relative registry, resolved lazily from the container when the constructor was not handed one.
     *
     * Nullable-and-lazy rather than required, deliberately: this class is `new`ed directly in
     * {@see BeamServiceProvider::discoverParticleAttributes()} AND in an unknown
     * number of host/package providers and tests across eleven repos (the same population that made
     * ticket 49's macro delete a flag day). Adding a third REQUIRED constructor argument would have been
     * a silent fatal at every one of those call sites, for a parameter every one of them wants the
     * singleton for anyway.
     */
    private function relatives(): ParticleRelativeRegistry
    {
        return $this->relatives ??= app(ParticleRelativeRegistry::class);
    }

    /**
     * Register the explicit class-strings and everything under the discover paths that carries a
     * `#[ParticleResource]`, `#[ParticleOp]` or `#[ParticleRelative]` attribute.
     *
     * ⚠️ **ONE filesystem walk, not three.** This used to call `$scanner->scan()` once per attribute,
     * and each call re-ran `classesIn()` — a full `Finder` walk plus a `class_exists()` on every `*.php`
     * under the paths. That was tolerable while the `$paths` half was dead code (measured 2026-08-29:
     * not one caller in the estate passed it). It is not tolerable now that every declaring package
     * scans its own declaration root at boot, so the paths are enumerated ONCE and each class is asked
     * for all three attributes. Behaviour is unchanged — `registerAttributed()` is exactly the
     * three-way test the three scans performed, minus {@see registerClass()}'s throw for a class that
     * carries none (an unattributed class under a scanned directory is the normal case, not an error).
     *
     * @param  array<int, class-string>  $classes  explicit annotated class list (cheap — always honoured)
     * @param  array<int, string>  $paths  filesystem paths to scan for annotated classes
     */
    public function discover(array $classes = [], array $paths = []): void
    {
        foreach ($classes as $class) {
            $this->registerClass($class);
        }

        if ($paths === []) {
            return;
        }

        foreach ((new AttributedClassScanner)->classesIn($paths) as $class) {
            $this->registerAttributed($class);
        }
    }

    /**
     * Register whichever of the three particle attributes $class carries, and say whether it carried any.
     *
     * The scan's counterpart to {@see registerClass()}: same three tests, same order, no throw. A class
     * the scanner surfaced is a file that happened to sit under a declaration root — silence is the
     * correct answer for it. A class a CALLER named is a claim, and {@see registerClass()} still fails
     * that claim loudly.
     *
     * @param  class-string  $class
     */
    private function registerAttributed(string $class): bool
    {
        $reflection = new ReflectionClass($class);
        $registered = false;

        if ($reflection->getAttributes(ParticleResource::class) !== []) {
            $this->registerResourceClass($class);
            $registered = true;
        }

        if ($reflection->getAttributes(ParticleOp::class) !== []) {
            $this->registerOpClass($class);
            $registered = true;
        }

        if ($reflection->getAttributes(ParticleRelative::class) !== []) {
            $this->registerRelativeClass($class);
            $registered = true;
        }

        return $registered;
    }

    /**
     * Reflect ONE explicitly-listed class and register whichever of the two attributes it carries (it may
     * carry both — a resource whose class also declares an op — though one-per-class is the norm).
     *
     * @param  class-string  $class
     */
    public function registerClass(string $class): void
    {
        if (! class_exists($class)) {
            throw new InvalidArgumentException("Particle attribute class [{$class}] does not exist.");
        }

        if (! $this->registerAttributed($class)) {
            throw new InvalidArgumentException(
                "Class [{$class}] carries none of #[ParticleResource], #[ParticleOp], #[ParticleRelative]."
            );
        }
    }

    /**
     * @param  class-string  $class
     */
    private function registerResourceClass(string $class): void
    {
        // `class:<FQCN>`: the annotated class declared itself. Discovery runs inside beam's provider
        // scope, so without this a host's own resources would record 'splicewire/laravel-beam'.
        $this->resources->register(self::resourceFromAttribute($class), by: Registrant::fromClass($class));
    }

    /**
     * Reflect a `#[ParticleResource]`-annotated class into a runtime {@see ParticleResourceRuntime}
     * DECLARATION — the SINGLE place the attribute is read (RDU-02). It carries both the REST/runtime
     * core AND the optional manifest fields the attribute now declares (RDU-02), plus the closure hooks
     * resolved by CONVENTION from `public static` methods (attributes can't carry closures). Static so
     * beam's {@see ParticleResourceRegistry} can project the SAME declaration into
     * Frame's manifest — one attribute, one reader, two transports (REST + Frame) off one registration.
     *
     * @param  class-string  $class
     */
    public static function resourceFromAttribute(string $class): ParticleResourceRuntime
    {
        $attribute = (new ReflectionClass($class))->getAttributes(ParticleResource::class)[0]->newInstance();

        return new ParticleResourceRuntime(
            key: $attribute->key,
            backing: $attribute->backing,
            // Single-class default: absent an explicit read Data class, the annotated class IS the projection.
            data: $attribute->data ?? $class,
            input: $attribute->input,
            includes: $attribute->includes,
            perPage: $attribute->perPage,
            prepare: self::conventionOn($class, 'prepare'),
            afterWrite: self::conventionOn($class, 'afterWrite'),
            project: self::conventionOn($class, 'project'),
            scope: self::conventionOn($class, 'scope'),
            operationScope: self::conventionOn($class, 'operationScope'),
            // The manifest fields the attribute now carries (RDU-02) — projected into Frame's
            // ResourceDefinition when this declaration is a framed admin resource.
            label: $attribute->label,
            form: $attribute->form,
            editData: $attribute->editData,
            createResultData: $attribute->createResultData,
            policy: $attribute->policy,
            readPolicy: $attribute->readPolicy,
            readBoundary: $attribute->readBoundary,
            // ADR-0230 Public Read: the guest field projection the attribute carries, and the guest row
            // narrowing resolved by convention (a `public static publicScope()` on the annotated class).
            publicRead: $attribute->publicRead,
            publicScope: self::conventionOn($class, 'publicScope'),
            query: $attribute->query,
            group: $attribute->group,
            icon: $attribute->icon,
            section: $attribute->section,
            navOrder: $attribute->navOrder,
            routeName: $attribute->routeName,
            layout: $attribute->layout,
            readOnly: $attribute->readOnly,
            deletable: $attribute->deletable,
            editable: $attribute->editable,
            showable: $attribute->showable,
            frame: $attribute->frame,
            singularLabel: $attribute->singularLabel,
            routeKey: $attribute->routeKey,
            handler: $attribute->handler,
            filterProvider: $attribute->filterProvider,
            summaryProvider: $attribute->summaryProvider,
            schemaRef: $attribute->schemaRef,
            createAffordance: $attribute->createAffordance,
            graph: $attribute->graph,
            requires: $attribute->requires,
            agent: $attribute->agent,
        );
    }

    /**
     * @param  class-string  $class
     */
    private function registerOpClass(string $class): void
    {
        $attribute = (new ReflectionClass($class))->getAttributes(ParticleOp::class)[0]->newInstance();

        $handle = $this->convention($class, 'handle');

        if ($handle === null) {
            throw new InvalidArgumentException(
                "Particle op [{$attribute->resource}.{$attribute->name}] ({$class}) must declare a "
                .'`public static function handle(...)` — the op has no host code otherwise.'
            );
        }

        $this->operations->register(new ParticleOperationRuntime(
            resource: $attribute->resource,
            name: $attribute->name,
            kind: $attribute->kind,
            model: $attribute->model,
            handle: $handle,
            ability: $attribute->ability,
            abilityModel: $attribute->abilityModel,
            respond: $this->convention($class, 'respond'),
            input: $attribute->input,
            output: $attribute->output,
            // ⚠️ `signed:` is here because it was NOT, for two days, and nothing could see the gap:
            // an attributed op silently took the runtime default `false`, so "cannot be signed" and
            // "declared unsigned" were the same reading. Every slot on `#[ParticleOp]` must appear in
            // this argument list — the twin declares, this line is the only thing that carries.
            signed: $attribute->signed,
            subject: $attribute->subject,
            method: $attribute->method,
            idConstraint: $attribute->idConstraint,
            delivery: $attribute->delivery,
            affordance: $attribute->affordance,
            summary: $attribute->summary,
            description: $attribute->description,
            errors: $attribute->errors,
            requires: $attribute->requires,
            recordsAssent: $attribute->recordsAssent,
            agent: $attribute->agent,
        ), by: Registrant::fromClass($class));
    }

    /**
     * Reflect a `#[ParticleRelative]`-annotated class into a runtime declaration and register it.
     *
     * The one thing the attribute cannot carry is a behavioural `via`, so it comes off the same
     * `public static` convention seam every other particle attribute uses — and the runtime keeps the
     * declaring CLASS NAME so the mount can stamp a serializable reference into the route defaults
     * instead of a Closure (api-surface-coherence ticket 51 §2).
     *
     * A class that declares BOTH a `via:` string and a `public static via()` is a declaration bug: the
     * two say different things about the same edge and silently preferring one is how a reader ends up
     * trusting the wrong half. It fails at registration.
     *
     * @param  class-string  $class
     */
    private function registerRelativeClass(string $class): void
    {
        $attribute = (new ReflectionClass($class))->getAttributes(ParticleRelative::class)[0]->newInstance();

        $convention = $this->convention($class, 'via');

        if ($attribute->via !== null && $convention !== null) {
            throw new InvalidArgumentException(
                "Particle relative [{$attribute->of}.{$attribute->child}] ({$class}) declares both a "
                .'`via:` relation name and a `public static via()` method. An edge has exactly one way '
                .'through; declare one of the two.'
            );
        }

        if ($attribute->via === null && $convention === null) {
            throw new InvalidArgumentException(
                "Particle relative [{$attribute->of}.{$attribute->child}] ({$class}) declares neither a "
                .'`via:` relation name nor a `public static via(...)` method — the edge has no way '
                .'through, so nothing could be mounted from it.'
            );
        }

        $this->relatives()->register(new ParticleRelativeRuntime(
            child: $attribute->child,
            of: $attribute->of,
            model: $attribute->model,
            via: $attribute->via ?? $convention,
            binding: $attribute->binding,
            at: $attribute->at,
            only: $attribute->only,
            names: $attribute->names,
            idConstraint: $attribute->idConstraint,
            childAt: $attribute->childAt,
            declaredBy: $class,
            ops: $attribute->ops,
            relatives: $attribute->relatives,
        ), by: Registrant::fromClass($class));
    }

    /**
     * Wrap a `public static` convention method as a Closure the runtime object accepts, or null if the
     * class doesn't declare it (each hook is optional but for the op's required `handle`).
     *
     * @param  class-string  $class
     */
    private function convention(string $class, string $method): ?Closure
    {
        return self::conventionOn($class, $method);
    }

    /**
     * Static twin of {@see self::convention()} — so {@see self::resourceFromAttribute()} (static, shared
     * with the Frame manifest projection) can wrap the same `public static` convention methods.
     *
     * @param  class-string  $class
     */
    private static function conventionOn(string $class, string $method): ?Closure
    {
        return method_exists($class, $method)
            ? Closure::fromCallable([$class, $method])
            : null;
    }
}
