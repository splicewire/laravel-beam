<?php

namespace Splicewire\Beam\Particle;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LogicException;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Agreements\Data\RequirementRefusalData;
use Splicewire\Beam\Agreements\RequirementAdmission;
use Splicewire\Beam\Authorization\AbilityResolver;
use Splicewire\Beam\Data\ResponseBody;
use Splicewire\Beam\Http\Contracts\ResponseEnvelope;
use Splicewire\Beam\Http\Particle\ParticleOperationController;
use Splicewire\Beam\Http\Particle\SseEmitter;
use Splicewire\Beam\Localization\CodedValidationException;
use Splicewire\Beam\Particle\Subject\SubjectResolvers;
use Splicewire\Beam\Rendering\DeclaresDelivery;

/**
 * Runs a declared {@see ParticleOperation} for any transport (ai-maturity-angle 01 Ruling 4, ticket 09).
 *
 * Everything here moved verbatim from `ParticleOperationController::invoke()` (lines 125-247 at beam 3be48cf6) and
 * its helpers: subject resolution (so `operationScope ?? scope`), the `abilityModel` three states, the mount's
 * effective ability and its `overridden` flag, requirement admission, the delivery format, input validation and
 * dispatch by kind. Nothing was rewritten on the way, so HTTP and a tool cannot answer "may this actor run this, on
 * what, with which input?" differently. {@see ParticleOperationController} reads its route and calls this.
 *
 * Two callers, one difference each:
 *
 *   - **HTTP** passes its real request, and the realm and ability overrides its route carries. A valid signature is
 *     still an admitting credential on that path, and the denial shapes stay the controller's.
 *   - **A tool** passes no request. The invoker builds a {@see DetachedRequest} from the input and the actor, which
 *     is the only request a tool call constructs. It has no signature plane, so `signed:` falls through to
 *     `ability:`. A Task dispatches queued, whatever the input says, and answers with the job reference.
 *
 * {@see check()} runs the same admission and stops before the handler (ticket 02's propose-time check).
 */
class OperationInvoker
{
    public function __construct(
        protected Dispatcher $bus,
        protected ResponseEnvelope $envelope,
        protected AbilityResolver $abilities,
        protected RequirementAdmission $requirements,
    ) {}

    /**
     * Resolve, authorize, admit, validate and run the operation.
     *
     * @param  array<string, mixed>  $parameters  the subject's coordinates (`['id' => …]` or `[]`); HTTP passes its
     *                                            route's whole parameter bag
     * @param  array<string, mixed>  $input  the caller's input. With no `$request`, it becomes the body of the
     *                                       {@see DetachedRequest}; HTTP passes `$request->all()`, which is what the
     *                                       real request already carries
     * @param  string|null  $realm  the mount's realm (`tenant` maps a declared ability through `$abilityOverrides`)
     * @param  array<string, string>|null  $abilityOverrides  the mount's ability map, read only in the tenant realm
     * @param  Request|null  $request  HTTP's real request; null for a tool call
     *
     * @throws AuthorizationException when the actor may not run it
     * @throws \Illuminate\Validation\ValidationException when its input is refused
     */
    public function invoke(
        ParticleOperation $operation,
        array $parameters,
        array $input,
        mixed $actor,
        ?string $realm,
        ?array $abilityOverrides,
        ?Request $request = null,
    ): mixed {
        $request ??= DetachedRequest::for($input, $actor);
        $admitted = $this->admit($operation, $parameters, $actor, $realm, $abilityOverrides, $request);

        if ($admitted instanceof JsonResponse) {
            return $admitted;
        }

        [$model, $call] = $admitted;

        return match ($operation->kind) {
            OperationKind::Task => $this->runTask($operation, $model, $request, $call),
            OperationKind::Stream => $this->runStream($operation, $model, $request, $call),
            default => $this->finish(
                $operation,
                $call !== null ? ($operation->handle)($call) : ($operation->handle)($model, $request, $request->user()),
                $model,
            ),
        };
    }

    /**
     * Everything {@see invoke()} does before the handler, and nothing after: resolve the subject, authorize, ask
     * requirement admission, check the format and validate the input. The handler is never called, so nothing is
     * dispatched or written (ai-maturity-angle 02 Ruling 4's propose-time check, the notice to ticket 09).
     *
     * It refuses with exactly what {@see invoke()} would: an {@see AuthorizationException}, a validation exception,
     * or the 428 requirement refusal returned as a response. Null means the call would run.
     *
     * @param  array<string, mixed>  $parameters
     * @param  array<string, mixed>  $input
     * @param  array<string, string>|null  $abilityOverrides
     */
    public function check(
        ParticleOperation $operation,
        array $parameters,
        array $input,
        mixed $actor,
        ?string $realm,
        ?array $abilityOverrides,
        ?Request $request = null,
    ): ?JsonResponse {
        $request ??= DetachedRequest::for($input, $actor);
        $admitted = $this->admit($operation, $parameters, $actor, $realm, $abilityOverrides, $request);

        return $admitted instanceof JsonResponse ? $admitted : null;
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @param  array<string, string>|null  $abilityOverrides
     * @return JsonResponse|array{0: mixed, 1: ?OperationCall} the 428 refusal, or the subject and the call
     */
    protected function admit(
        ParticleOperation $operation,
        array $parameters,
        mixed $actor,
        ?string $realm,
        ?array $abilityOverrides,
        Request $request,
    ): JsonResponse|array {
        // The operation's SUBJECT, through its declared resolver (particle-operation-surface ticket 02).
        //
        // This line used to be `$operation->model::query()->findOrFail($id)` — the entire subject
        // resolution for every operation. The default resolver now resolves through the resource's
        // BACKING, eager loads and public identifier, but deliberately not its list/read `scope`: this
        // invoker applies the operation's own declared authority below. Subject lookup first keeps
        // the resource's population boundary; only an explicitly split operationScope may omit
        // actor-relative list admission. It falls back to the old line verbatim
        // when the resource key is not registered.
        //
        // ⚠️ That last clause used to end "…which is the live `Sharing::attachTo()` / `market-products.*`
        // shape." It is not live. Booted-registry probe of all 21 `~/Herd` roots, 2026-08-31: 107
        // registered operations, 0 whose resource key is unregistered. The fallback is dead code kept
        // only while declaration sites migrate off the deprecated `$model` — see {@see ParticleOperation}.
        //
        // ⚠️ The resolver is handed PARAMETERS and an ACTOR, never the `Request`. Same reason
        // {@see AbilityResolver} refuses ambient auth: MCP over stdio has no HTTP request and no ambient
        // user, so a port that took one would be resolvable on this transport alone. The actor comes from
        // the caller (HTTP reads its {@see \Splicewire\Beam\Authorization\ActorPort}) rather than
        // `$request->user()` for exactly that reason.
        //
        // The scope's realm is the one the REST list hands the same scope: the route's own `realm` default
        // ({@see ParticleListQuery::routeRealm()}), never a parameter, so a client cannot choose it. It is NOT
        // `$realm` above, which is the mount's `_particle_frame_realm` for the ability and read guard. A
        // transport with no route (a DetachedRequest) hands null, the scope's own null branch.
        $model = SubjectResolvers::for($operation)->resolve(
            $operation,
            $parameters,
            $actor,
            ParticleListQuery::routeRealm($request),
        );

        // A validly-signed request is itself a credential (api-surface-coherence ticket 95). Checked
        // HERE and not in {@see AbilityResolver} on purpose: the resolver takes an actor argument and
        // deliberately never reads ambient authentication, because MCP over stdio has no request to
        // read a signature from. So the signature plane is the TRANSPORT's, alongside the denial shape
        // the transport already owns — and a tool, whose request is a {@see DetachedRequest} with no
        // signature plane, falls through to `ability:`.
        //
        // Sufficient, not required: it satisfies the ability, and an op that must ONLY be reachable
        // signed says so with Laravel's `signed` middleware on the mount, which refuses earlier than
        // this. Ordered before the ability so an ANONYMOUS signed-link holder is admitted rather than
        // measured against a policy that can only ever see an actor — the exact 403 that made
        // `beam-accounts`' `LogInAsUser` hand-roll its gate.
        $admittedBySignature = ! $request instanceof DetachedRequest
            && $operation->signed
            && $request->hasValidSignature();

        if (! $admittedBySignature && is_string($operation->ability)) {
            // Deny-default: the ability is checked against its declared subject.
            //
            // `abilityModel` chooses the PLANE, three-state (particle-operation-surface ticket 03):
            // `null` ⇒ the resolved instance; a class-string ⇒ a cross-model subject (run authorizes
            // `create` on Fragment); `false` ⇒ NO subject, which routes {@see AbilityResolver} to its
            // subject-free entitlement plane. An entitlement key checked WITH a subject silently
            // becomes a policy verb, which is why the third state exists.
            //
            // The DECISION goes through the shared {@see AbilityResolver} so HTTP and MCP cannot answer
            // "may this actor invoke this?" differently; the DENIAL SHAPE stays the transport's, which is
            // why the forbidden response is constructed here and not in the resolver. The actor is the
            // caller's for the same reason — the resolver must be asked the identical question by a
            // transport that has no ambient user.
            $subject = $operation->abilityModel === false
                ? null
                : ($operation->abilityModel ?? $model);

            // A string ability in is a string ability out: effectiveAbility() only swaps a string for a mapped string.
            /** @var string $ability */
            $ability = app(\Splicewire\Beam\Frame\ParticleResourceActions::class)
                ->effectiveAbility($operation, $realm, $abilityOverrides);

            // A mount override's target is asked as the permission it names when there is no subject (launch 72).
            $overridden = $ability !== $operation->ability;

            if ($this->abilities->denies($actor, $ability, $subject, $overridden)) {
                // AbilityResolver owns the shared HTTP/MCP decision. Once it refuses, HTTP may ask
                // Laravel's Gate for the policy's denial sentence; a refusal from another resolver
                // layer (for example credential scope) keeps the generic HTTP shape.
                $gateAbility = $subject === null && ! $overridden
                    ? $this->abilities->entitlementAbility($ability)
                    : $ability;
                $gate = Gate::forUser($actor);
                $response = $subject === null
                    ? $gate->inspect($gateAbility)
                    : $gate->inspect($gateAbility, $subject);

                if ($response->denied() && $response->message() !== '') {
                    throw new AuthorizationException($response->message());
                }

                throw new AuthorizationException;
            }
        }

        // `false` is DECLARED-ungated and `null` is UNDECLARED, and both fall through here today. They
        // are not the same fact and must not stay spelled the same: `false` is a reviewed decision
        // (`StopImpersonating` — an ability there locks the operator inside the impersonated session),
        // `null` is the residue {@see ParticleOperation::permissionName()} is scheduled to close.
        // {@see \Splicewire\Beam\Doctor\UngatedOperationAudit} is what keeps the residue counted.

        // Requirements are asked only after ability admission, and before any request validation. The actor
        // and subject are transport-neutral values; only the transport chooses the refusal shape.
        $refusal = $this->requirements->inspect(
            $actor,
            $operation->key(),
            $model,
            $this->requirements->submittedMembers(
                is_string($operation->input) ? $operation->input : null,
                $request->all(),
            ),
            is_string($operation->input) ? $operation->input : null,
        );

        if ($refusal !== null) {
            // The declared read, so a host-attached Requirement implies the slot (agreements 04); an author's
            // conflicting 428, or a 428 neither declared nor implied, still fails loudly.
            if (($operation->declaredErrors()[428] ?? null) !== RequirementRefusalData::class) {
                throw new LogicException(sprintf(
                    'Operation [%s] has outstanding requirements but does not declare [%s] at errors:428.',
                    $operation->key(), RequirementRefusalData::class,
                ));
            }

            return response()->json($refusal->toArray(), 428);
        }

        $this->format($operation, $request);

        // tutorial-dx 03: the input's `rules()` may type-hint this context (subject, request, actor) while it validates;
        // a handler that opts in with ONE OperationCall parameter then gets {context, validated DTO}. Every other handler
        // keeps the legacy (model, request, actor[, emit]) call, unchanged.
        $context = new OperationContext($model, $request, $request->user());
        $call = $this->withOperationContext($context, function () use ($operation, $request, $context): ?OperationCall {
            $validated = $this->validateInput($operation, $request);

            return OperationCall::wantedBy($operation->handle)
                ? new OperationCall($context, $this->validatedInput($operation, $validated))
                : null;
        });

        return [$model, $call];
    }

    /**
     * Enforce the operation's declared `delivery:` format enumeration before the handler runs, and hand
     * back the requested format — `null` for "the delivery's own default", which is never substituted
     * here.
     *
     * This is the deleted `RenderingsController::format()`, moved (particle-operation-surface 11 A6).
     * It is the ENFORCEMENT half of `delivery:`, and it is why ticket 13 could retire the rendering
     * subsystem without regressing format validation from enforced-and-published to per-rendering ad
     * hoc: the set the wire refuses is {@see DeclaresDelivery::formats()},
     * and it is the same expression `ParticleOperationParameterStrategy` publishes.
     *
     * Two silences, both deliberate and both reproducing today's behaviour exactly:
     *
     *   - an operation declaring NO `delivery:` validates nothing. Every declaration in the estate is
     *     in that state, so anything else would be a behaviour change dressed as an addition;
     *   - a delivery enumerating NO formats validates nothing either. It has one representation and no
     *     format axis, so there is nothing to validate against and no parameter documented. Rejecting a
     *     parameter it has never read would be a new behaviour dressed as a fix. `media.download` is
     *     exactly this case.
     *
     * The rejected value is NOT echoed back — a reflected-input smell, and the accepted set is the more
     * useful half of the message anyway.
     *
     * ⚠️ Ordered BEFORE {@see validateInput()} on purpose. `?format` is beam's parameter, forgiven by
     * {@see ParticleOperation::frameworkParameters()}, so an `input: false` op with a format axis would
     * otherwise be answered by `rejectInput()` first — the caller would learn "this operation accepts no
     * input" about a parameter the framework itself defines. Both orders are correct on a valid
     * request; only this one gives the right message on an invalid one.
     *
     * @internal public so {@see ParticleOperationController} keeps its protected seam
     */
    public function format(ParticleOperation $operation, Request $request): ?string
    {
        $format = $request->input(ParticleOperation::FORMAT_PARAMETER);

        if ($format === null) {
            return null;
        }

        $format = (string) $format;
        $accepted = $operation->formats();

        if ($accepted !== [] && ! in_array($format, $accepted, true)) {
            throw CodedValidationException::for(ParticleOperation::FORMAT_PARAMETER, ParticleRequestError::FormatUnsupported, [
                'accepted' => implode(', ', $accepted),
            ]);
        }

        return $format;
    }

    /**
     * Run `$run` with the operation's context bound, so an input's `rules(OperationContext $operation)` sees it; the
     * previous binding (an operation run inside another) is restored afterwards. Outside this window the container
     * refuses to build one ({@see \Splicewire\Beam\BeamServiceProvider}), so no `rules()` meets a context with no subject.
     *
     * @internal public so {@see ParticleOperationController} keeps its protected seam
     */
    public function withOperationContext(OperationContext $context, Closure $run): mixed
    {
        $container = app();
        $previous = rescue(fn () => $container->make(OperationContext::class), null, false);
        $container->instance(OperationContext::class, $context);

        try {
            return $run();
        } finally {
            $previous !== null ? $container->instance(OperationContext::class, $previous) : $container->forgetInstance(OperationContext::class);
        }
    }

    /**
     * A Task's job is serialized onto a queue, so it must carry domain values, never the per-request OperationCall, its
     * OperationContext or the Request (tutorial-dx 03). The job is serialized here exactly as the queue would, before
     * dispatch and whatever the connection (the sync driver and a faked bus never serialize). PHP's serializer walks the
     * whole graph, cycle-safe, including whatever a SerializableClosure carries; the call and the context refuse to be
     * serialized, and any other failure (a plain Closure, the Request's resolvers) is refused the same way, naming the fix.
     *
     * @internal public so {@see ParticleOperationController} keeps its protected seam
     */
    public function refuseCapturedCall(ParticleOperation $operation, mixed $job): void
    {
        if (! is_object($job)) {
            return;
        }

        try {
            serialize(clone $job);
        } catch (\Throwable $e) {
            throw new LogicException(sprintf(
                'The job [%s] of operation [%s.%s] cannot be queued: a Task job must not capture the per-request '
                .'OperationCall, its OperationContext or the Request, and must serialize. Copy the domain values it needs '
                .'into the job instead (tutorial-dx 03). Serializing it failed: %s',
                $job::class, $operation->resource, $operation->name, $e->getMessage(),
            ), previous: $e);
        }
    }

    /**
     * The input DTO an opting-in handler receives, made once from the VALIDATED payload (never the raw request), so a
     * field the rules did not admit cannot reach it; null without a Data-class `input:`.
     *
     * @param  array<array-key, mixed>|Arrayable<array-key, mixed>|null  $validated
     *
     * @internal public so {@see ParticleOperationController} keeps its protected seam
     */
    public function validatedInput(ParticleOperation $operation, array|Arrayable|null $validated): ?Data
    {
        $input = $operation->input;

        return is_string($input) && is_subclass_of($input, Data::class) && $validated !== null ? $input::from($validated) : null;
    }

    /**
     * Enforce the operation's declared `input:` before the handler runs.
     *
     * The declaration becomes the contract rather than staying implicit in the handler body, across all
     * three of its states (api-surface-coherence ticket 30):
     *
     *   - a class-string validates the payload;
     *   - `false` REJECTS one — an op that declares it accepts nothing must not silently ignore what it is
     *     sent, or "accepts nothing" is prose rather than a contract;
     *   - `null` is undeclared and stays untouched, which is the state every operation is in until the
     *     declaration sweep reaches it. {@see ParticleOperation} carries the schedule for closing it.
     *
     * @return array<array-key, mixed>|Arrayable<array-key, mixed>|null the validated payload of a Data-class `input:`, else null
     *
     * @internal public so {@see ParticleOperationController} keeps its protected seam
     */
    public function validateInput(ParticleOperation $operation, Request $request): array|Arrayable|null
    {
        $input = $operation->input;

        if ($input === false) {
            $this->rejectInput($operation, $request);

            return null;
        }

        if ($input !== null && is_subclass_of($input, Data::class)) {
            return $input::validate($request->all());
        }

        return null;
    }

    /**
     * Refuse a request that carries input to an operation declared to accept none.
     *
     * Only the op's OWN axis is examined, and which axis that is belongs to the mount rather than the
     * declaration: the mount chooses the HTTP method, so a GET op's input arrives as a query
     * string and every other op's as a body. Reading both would make `?async` — which is beam's parameter,
     * not the caller's payload — look like a violation on the very kind that defines it.
     *
     * What is forgiven comes from {@see ParticleOperation::frameworkParameters()} rather than from the
     * KIND, because the kind cannot see the declaration: a `signed:` op receives `expires`/`signature`
     * from Laravel's URL signer and no host `input:` could ever declare them, so asking the enum alone
     * read them as unexpected caller input and 422'd every signed link (ticket 95).
     *
     * A {@see DetachedRequest} is a POST, so a tool's input is read from its body.
     *
     * @internal public so {@see ParticleOperationController} keeps its protected seam
     */
    public function rejectInput(ParticleOperation $operation, Request $request): void
    {
        $source = match (true) {
            $request->isMethod('GET') => $request->query(),
            // A JSON body never reaches the `request` bag, so `post()` alone would read every JSON payload
            // as empty and this contract would enforce nothing on the format the API actually speaks.
            $request->isJson() => (array) $request->json()->all(),
            default => $request->post(),
        };

        $unexpected = array_diff(array_keys($source), $operation->frameworkParameters());

        if ($unexpected === []) {
            return;
        }

        throw CodedValidationException::many(array_fill_keys(
            array_values($unexpected),
            [ParticleRequestError::NoInputAccepted, ['operation' => $operation->name]],
        ));
    }

    /**
     * Turn a handler's return value into the response — the seam that lets an operation's business logic
     * return a PAYLOAD while response construction stays a separate concern, so the same logic can serve more
     * than one transport.
     *
     * Order is load-bearing:
     *
     *   1. The ENVELOPE itself passes through. {@see ResponseBody} is the estate's one JSON envelope
     *      (api-surface-coherence 130 — nine hosts deleted their copies and beam absorbed it) and it is ALSO
     *      a spatie `Data`, so without this rule the payload rule below read `created($payload)` as a
     *      declared payload and re-enveloped it: the status the projector chose became a 200 and the body
     *      `{data: {data: …}}` (beam-facade 194, measured on tower's `circuits.intake`). This is the
     *      status channel a declared `output:` slot lacks: a projector hands back the envelope it built
     *      through {@see ResponseEnvelope} and its status reaches the wire, with no ambient request read.
     *      The test is the class, not `Responsable` — every Data is Responsable, so a `Responsable` test
     *      here would swallow every declared payload. A host binding its own envelope adapter whose product
     *      is some OTHER Data subclass is outside this rule's reach; it renders, as tower did.
     *   2. A declared payload Data object is enveloped. This must come BEFORE the built-response rule because
     *      a spatie Data object is itself `Responsable`, so the pass-through check below would otherwise
     *      swallow every declared payload and this whole ticket would be a no-op.
     *   3. An already-built response passes through UNTOUCHED — the escape hatch, and it is load-bearing
     *      rather than defensive. Three live operations need it and each names a distinct reason: a binary
     *      download whose pass-through is a stated contract (flattening it into a JSON envelope would corrupt
     *      it), two operations returning a redirect alongside session mutation, and one carrying a specific
     *      accepted status code that a declared payload slot has no channel to express.
     *   4. Anything else — an array, null, a scalar — is returned as-is, which is exactly what every
     *      pre-existing read/write handler already did. That keeps this change additive: handlers already
     *      returning `['data' => …]` envelopes are not double-wrapped.
     *
     * `respond` is consulted for EVERY kind, not just the queued one, and receives the payload first and the
     * model second. Its own return runs back through the same rules, so a projector may hand back a payload
     * or a full response.
     *
     * @internal public so {@see ParticleOperationController} keeps its protected seam
     */
    public function finish(ParticleOperation $operation, mixed $payload, mixed $model): mixed
    {
        if ($operation->respond !== null) {
            $payload = ($operation->respond)($payload, $model);
        }

        // Rule 1: the envelope is not a payload. Checked before the Data rule because it IS a Data.
        if ($payload instanceof ResponseBody) {
            return $payload;
        }

        if ($payload instanceof Data) {
            return $this->envelope->item($payload);
        }

        return $payload;
    }

    /**
     * Hold the connection and stream the operation's frames. The host's `handle` receives an
     * {@see Emitter} as its 4th arg (after `$model, $request, $actor`) and pushes
     * `($event, $data)` frames; beam-core owns the `StreamedResponse` + SSE headers, so the plumbing every
     * hand-rolled streaming action copied (CircuitController::run/resume) lives here once (ADR-0160 §2/§3).
     *
     * @internal public so {@see ParticleOperationController} keeps its protected seam
     */
    public function runStream(ParticleOperation $operation, mixed $model, Request $request, ?OperationCall $call = null): mixed
    {
        // An opting-in Stream handler gets the call and the emitter as its second argument (tutorial-dx 03).
        $stream = SseEmitter::stream(
            fn ($emit) => $call !== null
                ? ($operation->handle)($call, $emit)
                : ($operation->handle)($model, $request, $request->user(), $emit),
        );

        // Consulted here too, so `respond` means the same thing on all four kinds. A stream's payload IS its
        // StreamedResponse — beam-core owns the SSE plumbing — so a projector can decorate it (extra headers,
        // a wrapper) but returning it untouched is the norm, and the default (no `respond`) is unchanged.
        return $this->finish($operation, $stream, $model);
    }

    /**
     * Dispatch a task's job sync or async per `?async` (default async). The SAME operation runs either way
     * with no host branching — the host's `handle` just returns the job.
     *
     * A {@see DetachedRequest} (a tool call) always dispatches queued and answers `['queued' => true, 'job' => …]`,
     * the reference the bus returned (ai-maturity-angle 01 Ruling 4): a model must not hold a worker inline.
     *
     * @internal public so {@see ParticleOperationController} keeps its protected seam
     */
    public function runTask(ParticleOperation $operation, mixed $model, Request $request, ?OperationCall $call = null): mixed
    {
        $job = $call !== null ? ($operation->handle)($call) : ($operation->handle)($model, $request, $request->user());

        if ($call !== null) {
            $this->refuseCapturedCall($operation, $job);
        }
        $detached = $request instanceof DetachedRequest;
        $async = $detached || $request->boolean(ParticleOperationController::ASYNC, true);
        $reference = null;

        if ($async) {
            $reference = $this->bus->dispatch($job);
        } else {
            set_min_time_limit(6 * 6000);
            $this->bus->dispatchSync($job);
        }

        // Null-guarded because a subject is OPTIONAL by declaration, not by accident: an operation may
        // declare `subject: NoSubject::class` (the `index`/`store`/`{resource}/schema` shape), whose
        // `resolve()` returns null and whose `yieldsSubject()` says so. Unguarded, such a Task fatals here
        // on a null dereference — after its job has already dispatched, so the work happens and the caller
        // sees a 500.
        //
        // Latent rather than live: all 26 operations registered at the flagship take the `subject: null`
        // default (⇒ `RecordSubject`), so `NoSubject` has zero live consumers today and this path has never
        // been reached. Confirmed by the gate-closed probe on particle-write-surface ticket 02, which is
        // also why this is a guard and not a redesign — the declaration already permits a subjectless
        // operation, so the controller has to.
        $model?->refresh();

        if ($detached) {
            return ['queued' => true, 'job' => $reference];
        }

        // A task's handler returns the JOB, not a payload, so the payload here is the dispatch OUTCOME. That
        // is what the default envelope has always reported, and a `respond` projector still gets the refreshed
        // model as its second argument — which is what both live projectors actually read.
        if ($operation->respond !== null) {
            return $this->finish($operation, ['queued' => $async], $model);
        }

        return $this->envelope->item(['queued' => $async]);
    }
}
