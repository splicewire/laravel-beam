<?php

namespace Splicewire\Beam\Http\Particle;

use Closure;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use RuntimeException;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Agreements\RequirementAdmission;
use Splicewire\Beam\Authorization\AbilityResolver;
use Splicewire\Beam\Authorization\ActorPort;
use Splicewire\Beam\Http\Contracts\ResponseEnvelope;
use Splicewire\Beam\Particle\Emitter;
use Splicewire\Beam\Particle\OperationCall;
use Splicewire\Beam\Particle\OperationContext;
use Splicewire\Beam\Particle\OperationInvoker;
use Splicewire\Beam\Particle\OperationKind;
use Splicewire\Beam\Particle\ParticleOperation;
use Splicewire\Beam\Particle\ParticleOperationRegistry;
use Splicewire\Beam\Particle\Subject\ResolvesOperationSubject;
use Splicewire\Beam\Routing\RecordKey;

/**
 * Runs a declared {@see ParticleOperation} mounted by `Particle::ops()` at
 * `{$method} /{resource}[/{coordinate}…]/{name}` — the coordinates being the declared subject's
 * `pathParameters()`, `{id}` for the default (particle-operation-surface 20). It supplies the
 * cross-cutting plumbing so the host's `handle` closure stays ordinary code:
 *
 *   1. resolve the operation (from the route defaults) + its SUBJECT, through the operation's declared
 *      {@see ResolvesOperationSubject} — by default the `{id}` record
 *      read THROUGH the resource, so it inherits the resource's row-level `scope` gate rather than the
 *      gate being CRUD-only;
 *   2. authorize its declared ability (deny-default — the same gate a hand-rolled action used) through
 *      the cross-transport {@see AbilityResolver}, so this transport shares its DECISION with MCP while
 *      keeping its own denial SHAPE (a forbidden status; MCP instead omits the tool from its listing);
 *   3. execute by kind — read/write call `handle` synchronously and return its response; a **task**
 *      builds a `ShouldQueue` job from `handle` and dispatches it **sync or async per `?async`** (the
 *      convention that replaces the copy-pasted `dispatch()`-vs-`dispatchSync()` branch); a **stream**
 *      holds the connection and pushes framed events through an {@see Emitter}
 *      (the SSE `StreamedResponse` plumbing every hand-rolled streaming action copied, ADR-0160 §2).
 *
 * The operation stays the host's: `handle` is their code (often literally a former controller method).
 *
 * The response the task's `respond` projector doesn't cover is built through the {@see ResponseEnvelope}
 * seam (ADR-0116), so beam-core owes nothing to the host's response DTO.
 */
class ParticleOperationController extends Controller
{
    /** Route-default keys naming the operation. */
    public const RESOURCE = '_particle_op_resource';

    public const NAME = '_particle_op_name';

    /**
     * The route default that names a mount's realm: the one key every reader takes it from (the list scope, the record
     * lookup, the write gate, the ability and read guards). A builder mount stamps it from `inRealm()`, and a host
     * stamps the same key at its realm boundary, so both mean the same thing (particle-graphql-projection 02 L5).
     */
    public const REALM = 'realm';

    /** Optional mount-local map from a declared ability to the ability this route enforces. */
    public const ABILITY_OVERRIDES = '_particle_ability_overrides';

    /**
     * The framework's own parameter on a {@see OperationKind::Task}: run the job queued (default) or inline.
     * Spelled here once and read everywhere through {@see OperationKind::frameworkParameters()}, so the
     * dispatch branch, the published reference and the input-less rejection cannot disagree about its name.
     */
    public const ASYNC = 'async';

    public function __construct(
        protected ParticleOperationRegistry $operations,
        protected Dispatcher $bus,
        protected ResponseEnvelope $envelope,
        protected AbilityResolver $abilities,
        protected ActorPort $actor,
        protected RequirementAdmission $requirements,
        ?OperationInvoker $invoker = null,
    ) {
        // Optional and last, so a subclass or host constructing this with the six arguments it always took still
        // builds; the default is the invoker over those same collaborators.
        $this->invoker = $invoker ?? new OperationInvoker($bus, $envelope, $abilities, $requirements);
    }

    protected OperationInvoker $invoker;

    /**
     * `$id` is nullable because the URL's coordinates are the declared subject's, not the mount's
     * (particle-operation-surface 20): an `ActorSubject`, `NoSubject` or `ParentSubject` op mounts with
     * no `{id}` at all, and a two-coordinate resolver reads its own names off the parameter bag. The
     * whole bag — path parameters plus the route defaults an edge stamped — is what `resolve()` gets.
     *
     * Everything after reading the route is {@see OperationInvoker::invoke()} (ai-maturity-angle 09), moved there
     * verbatim so a tool call runs the identical resolve → authorize → admit → validate → dispatch. This transport
     * keeps what is its own: the route's defaults, the `{id}` constraint, the mount's realm and ability overrides,
     * and its real request, whose valid signature still admits a `signed:` op.
     *
     * The actor comes from the {@see ActorPort} rather than `$request->user()`: the resolver must be asked the
     * identical question by a transport that has no ambient user.
     */
    public function invoke(Request $request, ?string $id = null): mixed
    {
        $defaults = $request->route()?->defaults ?? [];
        $resource = $defaults[static::RESOURCE] ?? throw new RuntimeException('Operation route missing its resource default.');
        $name = $defaults[static::NAME] ?? throw new RuntimeException('Operation route missing its name default.');

        $operation = $this->operations->get($resource, $name);

        if ($id !== null) {
            RecordKey::assertMatches($operation->idConstraint, $id, $operation->model ?? $operation->resource);
        }

        $routeRealm = is_string($defaults[static::REALM] ?? null) ? $defaults[static::REALM] : null;
        $routeOverrides = $routeRealm === 'tenant' && is_array($defaults[static::ABILITY_OVERRIDES] ?? null)
            ? $defaults[static::ABILITY_OVERRIDES]
            : ($routeRealm === 'tenant' ? [] : null);

        return $this->invoker->invoke(
            $operation,
            $request->route()?->parameters() ?? ['id' => $id],
            $request->all(),
            $this->actor->actor(),
            $routeRealm,
            $routeOverrides,
            $request,
        );
    }

    // The helpers below moved to {@see OperationInvoker} verbatim (ai-maturity-angle 09). These protected seams
    // stay so a subclass keeps reaching them; each delegates, and none carries logic of its own.

    /** @see OperationInvoker::format() */
    protected function format(ParticleOperation $operation, Request $request): ?string
    {
        return $this->invoker->format($operation, $request);
    }

    /** @see OperationInvoker::withOperationContext() */
    protected function withOperationContext(OperationContext $context, Closure $run): mixed
    {
        return $this->invoker->withOperationContext($context, $run);
    }

    /** @see OperationInvoker::refuseCapturedCall() */
    protected function refuseCapturedCall(ParticleOperation $operation, mixed $job): void
    {
        $this->invoker->refuseCapturedCall($operation, $job);
    }

    /**
     * @param  array<array-key, mixed>|Arrayable<array-key, mixed>|null  $validated
     *
     * @see OperationInvoker::validatedInput()
     */
    protected function validatedInput(ParticleOperation $operation, array|Arrayable|null $validated): ?Data
    {
        return $this->invoker->validatedInput($operation, $validated);
    }

    /**
     * @return array<array-key, mixed>|Arrayable<array-key, mixed>|null
     *
     * @see OperationInvoker::validateInput()
     */
    protected function validateInput(ParticleOperation $operation, Request $request): array|Arrayable|null
    {
        return $this->invoker->validateInput($operation, $request);
    }

    /** @see OperationInvoker::rejectInput() */
    protected function rejectInput(ParticleOperation $operation, Request $request): void
    {
        $this->invoker->rejectInput($operation, $request);
    }

    /** @see OperationInvoker::finish() */
    protected function finish(ParticleOperation $operation, mixed $payload, mixed $model): mixed
    {
        return $this->invoker->finish($operation, $payload, $model);
    }

    /** @see OperationInvoker::runStream() */
    protected function runStream(ParticleOperation $operation, mixed $model, Request $request, ?OperationCall $call = null): mixed
    {
        return $this->invoker->runStream($operation, $model, $request, $call);
    }

    /** @see OperationInvoker::runTask() */
    protected function runTask(ParticleOperation $operation, mixed $model, Request $request, ?OperationCall $call = null): mixed
    {
        return $this->invoker->runTask($operation, $model, $request, $call);
    }
}
