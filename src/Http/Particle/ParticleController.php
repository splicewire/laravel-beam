<?php

namespace Splicewire\Beam\Http\Particle;

use Closure;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\MorphOneOrMany;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Rushing\LaravelDataSchemasScribe\Attributes\QueryFromData;
use Schemastud\Frame\Data\ResourceQueryData;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Agreements\RequirementAdmission;
use Splicewire\Beam\Authorization\ActorPort;
use Splicewire\Beam\Authorization\ResourceReadGuard;
use Splicewire\Beam\Authorization\RowAuthorization;
use Splicewire\Beam\Doctor\UngatedResourceReadAudit;
use Splicewire\Beam\Filters\ResourceFilterDefinition;
use Splicewire\Beam\Http\Contracts\ResponseEnvelope;
use Splicewire\Beam\Localization\CodedHttpException;
use Splicewire\Beam\Localization\CodedNotFoundHttpException;
use Splicewire\Beam\Localization\CodedValidationException;
use Splicewire\Beam\Particle\Backing\AcceptsPayloadWrites;
use Splicewire\Beam\Particle\Backing\BackingResolver;
use Splicewire\Beam\Particle\Backing\EnrichesProjectedRecords;
use Splicewire\Beam\Particle\Backing\ProjectsPayload;
use Splicewire\Beam\Particle\Backing\QueriesRecords;
use Splicewire\Beam\Particle\Backing\ResolvesRecord;
use Splicewire\Beam\Particle\Backing\StreamsRecords;
use Splicewire\Beam\Particle\Backing\SuppliesParticleWriter;
use Splicewire\Beam\Particle\Backing\UsesActorOwnership;
use Splicewire\Beam\Particle\Backing\WritesRecords;
use Splicewire\Beam\Particle\Contribution\ContributionProjector;
use Splicewire\Beam\Particle\Contribution\ResourceContributionRegistry;
use Splicewire\Beam\Particle\ParticleFrameResourceHandler;
use Splicewire\Beam\Particle\ParticleListQuery;
use Splicewire\Beam\Particle\ParticleRequestError;
use Splicewire\Beam\Particle\ParticleResource;
use Splicewire\Beam\Particle\ParticleResourceRegistry;
use Splicewire\Beam\Particle\Subject\ResourceRecordLookup;
use Splicewire\Beam\Read\Contracts\ParticleHydrator;
use Splicewire\Beam\Read\ReadContext;
use Splicewire\Beam\Read\ResolvedRecordPublicProjector;
use Splicewire\Beam\Realm\RealmEntitlementResourceGate;
use Splicewire\Beam\Write\GateWriteGate;
use Splicewire\Beam\Write\ModelAttributeMapper;
use Splicewire\Beam\Write\ParticleWriter;
use Splicewire\Beam\Write\PolicyWriteGate;
use Splicewire\Beam\Write\WriteRequirement;

/**
 * The generic REST controller every model-backed resource can ride instead of hand-rolling
 * index/show/store/update/destroy. It wires the two beam seams — the {@see ParticleWriter} write pipeline
 * (validate→authorize→persist→emit) and the {@see ParticleHydrator} read seam (hydrate→project) — against a
 * declarative {@see ParticleResource}, so a plain CRUD resource needs zero controller code and a nearly-
 * plain one needs only its bespoke deltas.
 *
 * Authorization is deny-by-default and unchanged from a hand-rolled controller: the writer's `WriteGate`
 * delegates create/update to the model's policy; `show`/`destroy` authorize `view`/`delete`; and the list
 * query's own row-scoping (the data-filters resource) is the read gate for `index`.
 *
 * THREE WAYS TO MOUNT IT (see {@see ParticleResource}):
 *   - **inline** — `Route::particleResource('saved-filters', 'saved_filter')` points conventional routes
 *     here with a `_particle` route-default naming the registered resource; no subclass.
 *   - **extension** — `class SiloController extends ParticleController` overrides {@see ParticleResource()}
 *     and adds bespoke actions that call the inherited internals (`writeParticle`, `findParticle`, …).
 *
 * The ONE app-coupling this surface used to carry — the app's `Splicewire\Beam\Data\ResponseBody` — is hoisted behind
 * the {@see ResponseEnvelope} port (ADR-0116): beam-core builds its `{ data: … }` JSON through the seam,
 * and a host binds its own envelope adapter so its responses stay byte-compatible.
 *
 * @api
 */
class ParticleController extends Controller
{
    use AuthorizesRequests;

    /** Route-default key naming the {@see ParticleResource} for the inline tier. */
    public const RESOURCE = '_particle';

    /**
     * The pagination query keys the generic index reads. Named here rather than inlined so the reference
     * DOCUMENTS the same words the controller ACCEPTS — the optional documentation projection
     * derives the parameter names from these constants instead of restating them, which is what lets the
     * camelCase cutover flip one word in one place and carry the docs with it.
     */
    public const PAGE = 'page';

    public const PER_PAGE = 'perPage';

    /**
     * The keyset cursor a STREAMED index reads instead of {@see PAGE} (composite-backing 04). Spelled
     * the same word `ParticleFrameResourceHandler::streamedIndex()` already reads off the request, so
     * one page-2 link works on both transports.
     */
    public const CURSOR = 'cursor';

    /**
     * The route parameter naming the SUBJECT of a show/update/destroy — read by name (see
     * {@see subjectId()}), which is what makes a standalone and a relative mount resolve identically.
     * Named here for the same reason as {@see PAGE}: {@see ParticleUrlParameterStrategy} documents
     * the parameter this controller resolves, and a second spelling of the word is a drift window.
     */
    public const SUBJECT = 'id';

    /**
     * Route-default keys naming the optional **relative** context (HTTP-02). When present, the resource is
     * mounted *through* a route-model-bound relative (e.g. `/fragments/{fragment}/media`): {@see RELATIVE}
     * carries the bound parent model instance, {@see VIA} the relation name (string) or class-string scope the
     * child list/create is based on. Absent (the default) ⇒ the standalone path, byte-for-byte today's code.
     */
    public const RELATIVE = '_particle_relative';

    public const RELATIVE_MODEL = '_particle_relative_model';

    public const VIA = '_particle_via';

    public function __construct(
        protected ParticleWriter $writer,
        protected ParticleHydrator $hydrator,
        protected ParticleResourceRegistry $registry,
        protected ResponseEnvelope $envelope,
    ) {}

    #[QueryFromData(ResourceQueryData::class)]
    public function index(Request $request): Responsable
    {
        $resource = $this->particleResource($request);
        $ctx = ReadContext::list($resource->includes, $request->user());
        $facets = $this->facets($request);

        // Relative mount (HTTP-02): when the route bound a relative, the index is a listing THROUGH it
        // (`$relative->{via}()` / the declared static scope) instead of `model::query()` — the child rows a caller
        // sees are exactly the ones hanging off the bound parent. Absent a relative, this is
        // null and the standalone path below is byte-for-byte today's code.
        $relativeQuery = $this->relativeBaseQuery($request);

        // UX-08c: a declared read ability gates the list through a relative mount too.
        ResourceReadGuard::forApp()->inspectDeclaredAbility($resource, Gate::forUser($request->user()), $request)->authorize();

        // ADR-0230: a guest reads a resource only through its declared Public Read. The standalone path's
        // read binding below refuses a guest without one, but a relative mount does not reach it, so
        // the guest gate is asked here for both. A signed-in reader is left to the binding below.
        ResourceReadGuard::forApp()->inspectGuestReadFor($resource, $request->user())->authorize();

        // credential-scope 07 R1: a relative mount lists through the bound parent and never reaches the read binding
        // below, so a scoped token is asked the resource's read name here (fleet ADR 0006: reads fail closed too).
        if ($relativeQuery !== null) {
            ResourceReadGuard::forApp()->inspectScopeUnlessDeclared($resource, $request)->authorize();
        }

        // beam-docs-satellite 65: a standalone list whose read is gated by NOTHING fails closed here, on
        // read — never at the mount, because whether a host's mount is scoped is a host fact.
        if ($relativeQuery === null) {
            // ADR-0230 (0230-…md:68-69): the same decision as denyUngatedRead(), except that a signed-in reader whose own
            // read is refused, with a Public Read declared, is bound to that floor instead of refused: the list query then
            // narrows to the Public Read's scope and filters, and each row projects through its Data class.
            $ctx->publicProjection = ResourceReadGuard::forApp()->bindReadContext($resource, $request)->publicProjection;
            $ctx->resource = $resource->key;

            // composite-backing 04: a backing that only STREAMS has no `Builder` for the three lines
            // below to paginate, and until now that meant the whole resource was unservable over REST
            // — `queryableBacking()` threw by name. It is served here instead, because a LIST does not
            // actually need a builder; only subject resolution and a relative mount do, and both still
            // demand `QueriesRecords`. Its declared vocabulary describes the controls interpreted by the backing.
            if ($this->streamsOnly($resource)) {
                // A stream has no query for the public floor to narrow: streamedIndex() hands the backing the raw facets
                // and serves its rows as they come, so the Public Read's scope, filter allowlist and projection cannot be
                // applied. A signed-in reader bound to that floor is therefore refused here, exactly as before ADR-0230's
                // fallback (the guard's own refusal), unless the floor IS the whole read: the Public Read is the
                // resource's own Data and no public scope narrows it (calcucrypt's PlanCatalog-backed `plans`).
                if ($request->user() !== null && $ctx->publicProjection && ! $this->publicFloorIsTheWholeRead($resource)) {
                    ResourceReadGuard::forApp()->inspectRead($resource, $request)->authorize();
                }

                $this->admitRequirements($resource->readBehavior(), null, $resource, $request);

                return $this->streamedIndex($request, $resource, $ctx, $facets);
            }
        }

        // agreements 05: after every read guard above, so a caller refused the read never learns its Requirements.
        $this->admitRequirements($resource->readBehavior(), null, $resource, $request);

        $query = app(ParticleListQuery::class)->forList($resource, $facets, $request, $relativeQuery);

        $page = $query->paginate($request->integer(self::PER_PAGE, $resource->perPage), ['*'], self::PAGE);
        $page->through(fn (Model $record) => $this->projectRecord($resource, $record, $ctx, $facets));

        $backing = $resource->backing();
        if ($backing instanceof EnrichesProjectedRecords) {
            $page->setCollection(collect($backing->enrich($page->items(), $request->user())));
        }

        return $this->envelope->paginated($page);
    }

    /**
     * The resource's backing, asserted to compose an Eloquent query.
     *
     * The REST transport's subject resolution and relative-mount base both need a `Builder` they can go
     * on composing (a relation scope, the `scope` closure, `findOrFail`), which is
     * {@see QueriesRecords} — the Eloquent-only capability, not the general {@see StreamsRecords} one.
     * A resource whose backing merely streams cannot be resolved to a SUBJECT here, and says so by name
     * rather than failing later on a method the returned value does not have.
     *
     * ⚠️ This used to read "cannot be served here", and that was true of the whole resource until
     * composite-backing 04: `index()` now serves a streams-only backing through
     * {@see streamedIndex()}, because a list needs no builder. Show/update/destroy and a relative mount
     * still do, and still come through this assertion.
     */
    protected function queryableBacking(ParticleResource $resource, ?Request $request = null): QueriesRecords
    {
        $backing = $resource->backing($request);

        if (! $backing instanceof QueriesRecords) {
            throw new RuntimeException(
                "Resource [{$resource->key}] cannot be served over REST: its backing [".$backing::class
                .'] does not implement '.QueriesRecords::class.'.'
            );
        }

        return $backing;
    }

    /**
     * The resource's backing, asserted to write.
     *
     * ⚠️ This is a LAST-LINE assertion, not the gate. Capability is checked at REGISTRATION
     * ({@see BackingResolver::assertAffordancesWithinCapability()}),
     * so a resource declaring `creatable` against a non-writing backing never boots. Reaching this
     * throw means a store arrived for a resource that declared no create affordance at all.
     */
    protected function writableBacking(ParticleResource $resource, ?Request $request = null): WritesRecords
    {
        $backing = $resource->backing($request);

        if (! $backing instanceof WritesRecords) {
            throw new RuntimeException(
                "Resource [{$resource->key}] cannot be written: its backing [".$backing::class
                .'] does not implement '.WritesRecords::class.'.'
            );
        }

        return $backing;
    }

    /**
     * Does this resource's list have to be STREAMED rather than queried — i.e. does its backing yield
     * records without composing an Eloquent `Builder`?
     *
     * The question is asked as "streams AND does not query", not "is a composite": an Eloquent backing
     * also streams (via `BacksEloquent`), and routing it here would drop the data-filters surface,
     * saved filters and the declared default sort for ~30 resources that have all three.
     */
    /** Whether the Public Read narrows nothing: it is the resource's own Data, and no public scope narrows its rows. */
    protected function publicFloorIsTheWholeRead(ParticleResource $resource): bool
    {
        return $resource->publicRead !== null && $resource->publicRead === $resource->data && $resource->publicScope === null;
    }

    protected function streamsOnly(ParticleResource $resource): bool
    {
        $backing = $resource->backing();

        return $backing instanceof StreamsRecords && ! $backing instanceof QueriesRecords;
    }

    /**
     * The list for a streams-only backing: the request's opaque `filter[…]` bag, cursor and `perPage`
     * handed to the backing, whose page is projected and wrapped in the cursor envelope.
     *
     * Three things are worth stating about what this does NOT do, because each is a builder-shaped
     * habit that has no meaning here:
     *
     *  - it does not apply `$resource->scope`, which is a `Closure(Builder)`. A streams-only list's row
     *    gate is the backing's own narrowing (an arm that scopes to the actor), plus the class-level
     *    gate the read binding (`ResourceReadGuard::bindReadContext()`) already required of the caller before this
     *    method runs;
     *  - it does not sort. The order is the backing's declared one (a composite's `sortKey`, descending);
     *    a `sort=` parameter naming something the arms do not page by cannot be honoured after the fact
     *    without re-reading everything, which is the defect the composite exists to remove;
     *  - it reads `cursor`, never `page`. Offsets across N merged sources are the O(everything) paging
     *    this replaces.
     *
     * ⚠️ The next cursor is taken BEFORE the rows are projected. A stock `CursorPaginator` derives it
     * from the last item's own attributes, so reading it off a page whose models have already become
     * `Data` objects answers null (or throws) — the exact bug the {@see ResponseEnvelope::streamed()}
     * signature is shaped to make impossible for its callers.
     *
     * @param  array<string, mixed>  $facets  the opaque `filter[...]` bag, forwarded verbatim
     */
    protected function streamedIndex(Request $request, ParticleResource $resource, ReadContext $ctx, array $facets): Responsable
    {
        app(ResourceFilterDefinition::class)->definition($resource->key);
        abort_if($request->query('filterVariant') !== null, 404);
        /** @var StreamsRecords $backing */
        $backing = $resource->backing();

        $perPage = max(1, $request->integer(self::PER_PAGE, $resource->perPage));
        $cursor = $request->query(self::CURSOR);

        $page = $backing->records($facets, is_string($cursor) ? $cursor : null, $perPage);
        $nextCursor = $page->nextCursor()?->encode();

        return $this->envelope->streamed(
            array_map(fn (mixed $item) => $this->projectStreamedRecord($resource, $item, $ctx, $facets), $page->items()),
            $perPage,
            $nextCursor,
        );
    }

    /**
     * Project one row of a streamed page.
     *
     * A streamed row is not necessarily a `Model` — an arm over a read-model yields whatever its service
     * hands back — so this cannot be {@see projectRecord()}, which takes one and runs the contribution
     * fold against it. The three cases, in the order they are asked:
     *
     *  - already a `Data` (an arm that projects its own rows, as `ResolvesRecord` arms do) — served as-is;
     *  - a `Model` — the declaration's own `project:`/`data:` projection AND the contribution fold, so a
     *    model-bearing arm reads exactly as the same model would through the queried path;
     *  - anything else — the declaration's `data:` class named constructor, matching
     *    {@see ParticleFrameResourceHandler::streamedIndex()} so the two
     *    transports project one row the same way.
     *
     * @param  array<string, mixed>  $facets
     */
    protected function projectStreamedRecord(ParticleResource $resource, mixed $item, ReadContext $ctx, array $facets): mixed
    {
        if ($item instanceof Data) {
            return $item;
        }

        if ($item instanceof Model) {
            return $this->projectRecord($resource, $item, $ctx, $facets);
        }

        return $resource->data !== null ? $resource->data::from($item) : $item;
    }

    public function show(Request $request, string $id): Responsable
    {
        $resource = $this->particleResource($request);
        $backing = $resource->backing($request);

        // A model-less detail read follows Frame's resolved-record path. Keep the established
        // QueriesRecords flow below unchanged: its model policy and scoped lookup still apply.
        if ($backing instanceof ResolvesRecord && ! ($backing instanceof QueriesRecords)) {
            ResourceReadGuard::forApp()->bindReadContext($resource, $request);

            $filters = $this->facets($request);
            $filters['source'] = (string) $request->query('source', '');
            $resolved = $backing->resolve($this->subjectId($request, $id), $filters);

            if ($resolved === null) {
                throw new CodedNotFoundHttpException(ParticleRequestError::RecordNotFound, ['resource' => $resource->key]);
            }

            $this->admitRequirements($resource->readBehavior(), null, $resource, $request);

            // ResponseEnvelope has no meta argument, so the shared projector keeps schemaRef in the payload.
            return $this->envelope->item(ResolvedRecordPublicProjector::project($resource, $resolved, $request));
        }

        // UX-08c: a declared read ability refuses before the record is even looked up.
        ResourceReadGuard::forApp()->inspectDeclaredAbility($resource, Gate::forUser($request->user()), $request)->authorize();
        // ADR-0230: a guest reads a resource only through its declared Public Read — so the model policy's
        // `view` below never decides a guest's read of a resource that declares none. Signed-in reader untouched.
        ResourceReadGuard::forApp()->inspectGuestReadFor($resource, $request->user())->authorize();
        $model = $this->findParticle($resource, $this->subjectId($request, $id), $request);
        // ADR-0230: the declared Public Read and scoped lookup admit a guest. A signed-in reader meets the model policy;
        // refused, with a Public Read declared, they still receive what a guest would (0230-…md:68-69): the record is
        // looked up again inside the Public Read's scope (a private record still 404s) and projected through its Data.
        if ($resource->backing($request) instanceof UsesActorOwnership) {
            ResourceReadGuard::forApp()->inspectRead($resource, $request)->authorize();
        } elseif ($request->user() !== null) {
            $own = Gate::inspect('view', $model);
            if ($own->denied()) {
                if ($resource->publicRead === null) {
                    $own->authorize();
                }
                ResourceReadGuard::forApp()->bindPublicFloor($resource, $request);
                $model = $this->findParticle($resource, $this->subjectId($request, $id), $request);
            }
        } elseif ($resource->publicRead === null) {
            $this->authorize('view', $model);
        }

        // agreements 05: after the view/ownership checks; a guest admitted by a Public Read still meets it.
        $this->admitRequirements($resource->readBehavior(), $model, $resource, $request);

        return $this->respond($resource, $model, $request);
    }

    public function store(Request $request): Responsable
    {
        return $this->createParticle($request, created: true);
    }

    /**
     * The create body. `store()` calls it with `created: true` (a REST `201`); an extending controller whose
     * legacy verb answered `200` (e.g. Silo's `POST /silos`) rides it with the default `created: false`.
     */
    protected function createParticle(Request $request, bool $created = false): Responsable
    {
        $resource = $this->particleResource($request);
        $this->assertRealmWritable($resource, $request, 'store');
        $input = $this->parseInput($resource, $request);

        // Relative mount (HTTP-02): create THROUGH the bound relation so the FK is set from the bound parent
        // — structural association, never a forgeable body field. `newRelativeModel` returns a fresh model
        // whose inverse is pre-associated (the relation-name `via:` form); a static-scope `via:` can't
        // auto-associate, so it falls back to a plain `new` and pairs with the resource's own prepare hook.
        // Absent a relative, this is the backing's own fresh record — today's exact code path for an
        // EloquentBacking, which is `new $model`.
        //
        // ⚠️ particle-write-surface 07: `newRecord()` now returns a `WritableRecord` envelope so the write
        // CAPABILITY stops naming Eloquent (a backing over an external system could not implement it at
        // all before). `->model()` is the single named seam where the PIPELINE's remaining Eloquent
        // requirement is asserted — everything from `$resource->prepare` down through `ParticleWriter`,
        // the write gate and `BeamParticlePersisted` is still Model-typed, and 07 scopes that migration
        // out as a map. It refuses with `WriteSubjectNotEloquent`, not a TypeError, so the gap is legible.
        $model = $this->newRelativeModel($request) ?? $this->writableBacking($resource, $request)->newRecord()->model();
        if ($resource->prepare !== null) {
            ($resource->prepare)($model, $input, $request->user());
        }

        $model = $this->writeParticle($resource, $model, $input, $request->user(), $request);

        return $this->respond($resource, $model, $request, created: $created);
    }

    public function update(Request $request, string $id): Responsable
    {
        $resource = $this->particleResource($request);
        $this->assertRealmWritable($resource, $request, 'update');
        $input = $this->parseInput($resource, $request);
        $model = $this->findParticle($resource, $this->subjectId($request, $id), $request);

        if ($resource->prepare !== null) {
            ($resource->prepare)($model, $input, $request->user());
        }

        $model = $this->writeParticle($resource, $model, $input, $request->user(), $request);

        return $this->respond($resource, $model, $request);
    }

    public function destroy(Request $request, string $id): Responsable
    {
        $resource = $this->particleResource($request);
        $this->assertRealmWritable($resource, $request, 'destroy');
        $model = $this->findParticle($resource, $this->subjectId($request, $id), $request);
        if ($resource->backing($request) instanceof UsesActorOwnership) {
            abort_if($resource->policy === null, 403);
            Gate::forUser($request->user())->authorize($resource->policy, $model);
        } else {
            $this->authorize('delete', $model);
        }
        // agreements 05: after the delete ability, before anything is removed.
        $this->admitRequirements($resource->writeBehavior(), $model, $resource, $request);
        $model->delete();

        return $this->envelope->item(null);
    }

    // ---- Internals — the seam an extending controller rides for its bespoke actions -----------------

    /**
     * The realm write gate on REST (particle-graphql-projection 02 L4). {@see ParticleMounter::declaredVerbs()}
     * mounts the write verbs from the base declaration before any realm is known, so a realm overlay that
     * closes a write reached the manifest but not this route: under a realm, store answered 201 over a
     * `readOnly: true` overlay. The rule is Frame's (L3), asked from the one place
     * ({@see ParticleResourceRegistry::permitsUnderRealm()}): it refuses only what the realm closes over a
     * declaration that opens it, so a host's explicit `only()` route over a read-only declaration still stands.
     * The realm comes only from the route's `defaults['realm']`, and the refusal is 405 `action_not_supported`.
     * Without a realm nothing changes.
     */
    protected function assertRealmWritable(ParticleResource $resource, Request $request, string $action): void
    {
        if (! $this->registry->permitsUnderRealm($resource->key, $action, ParticleListQuery::routeRealm($request))) {
            throw new CodedHttpException(405, ParticleRequestError::ActionNotSupported, ['action' => $action, 'resource' => $resource->key]);
        }
    }

    /**
     * The resource this controller serves. The inline tier resolves it from the route default + registry;
     * an extending controller OVERRIDES this to return its declaration directly.
     */
    protected function particleResource(Request $request): ParticleResource
    {
        $key = $request->route()?->defaults[static::RESOURCE] ?? null;

        if ($key === null) {
            throw new RuntimeException(static::class.' has no particle resource — override particleResource() or mount via Particle::mount().');
        }

        return $this->registry->get($key);
    }

    /**
     * The optional **relative** context (HTTP-02): the route-model-bound parent + the `via` (relation name
     * or declared static scope) a `Particle::relative` mount stamped into the route defaults, or
     * `[null, null]` when the resource is mounted standalone (every existing resource — today's exact path).
     *
     * The macro stamps the binding PARAM NAME (`RELATIVE`) into defaults; the bound Model itself is resolved
     * per-request off the route parameter (Laravel's route-model binding), read here.
     *
     * @return array{0: ?Model, 1: string|Closure|null}
     */
    protected function relativeContext(Request $request): array
    {
        $route = $request->route();
        $binding = $route?->defaults[static::RELATIVE] ?? null;
        $model = $route?->defaults[static::RELATIVE_MODEL] ?? null;
        $via = $route?->defaults[static::VIA] ?? null;

        if ($route === null || $binding === null || $via === null || $model === null) {
            return [null, null];
        }

        // The route-model binding may already have substituted a Model (when SubstituteBindings ran); else
        // the parameter is the raw id — resolve it here (findOrFail → the same 404 a stranger parent gets).
        $bound = $route->parameter($binding);
        $relative = $bound instanceof Model ? $bound : $model::query()->findOrFail($bound);

        return [$relative, $this->resolveVia($via)];
    }

    /**
     * Normalize the stamped `VIA` into a relation name or a Closure produced from a declared static scope.
     *
     * Resolution happens ONCE, in {@see relativeContext()}, so every downstream reader
     * ({@see relativeBaseQuery()}, {@see newRelativeModel()}) keeps its existing `is_string` /
     * `instanceof Closure` test and is correct without knowing this form exists. In particular
     * `newRelativeModel()` must NOT see a class name: it treats a string as a relation and would call
     * `$parent->{Edge::class}()`.
     *
     * Registration validates class scopes and relation names before their string is stamped.
     */
    protected function resolveVia(string|Closure $via): string|Closure
    {
        if ($via instanceof Closure || ! class_exists($via)) {
            return $via;
        }

        if (! method_exists($via, 'via')) {
            throw new InvalidArgumentException("Particle relative via class [{$via}] must define public static via().");
        }

        $method = new \ReflectionMethod($via, 'via');

        if (! $method->isPublic() || ! $method->isStatic()) {
            throw new InvalidArgumentException("Particle relative via class [{$via}] must define public static via().");
        }

        return Closure::fromCallable([$via, 'via']);
    }

    /**
     * The list/resolve base query THROUGH the bound relative, or null when there is no relative context.
     * A relation-name `via:` bases on `$relative->{via}()` (Eloquent handles hasMany / hasManyThrough /
     * belongsToMany "through" for free); a resolved `public static via()` scope applies the query callback.
     */
    /**
     * beam-docs-satellite 65's ruling, enforced where it can be computed: a standalone list read that is
     * UNSCOPED (no predicate in its data-filters base, no `scope` closure), POLICY-LESS (nothing bound for
     * its model), and mounted with NO tenancy on its route answers a caller with 403 rather than every row.
     *
     * Decided by api-surface-coherence 135 (a read falls through to the SCOPE — a posture that presupposes
     * one exists), registry-kernel 72 §B ({@see RowAuthorization} fails
     * CLOSED), and AGENTS.md's gate-posture rule: a 200 from a resource with no scope and no policy is
     * success by not checking. 65 measured three package queries whose docblocks NAMED their gate — "the
     * schema the connection resolves to, plus the middleware on each host's mount" — and one host mounted
     * one of them centrally with neither. Prose nominates; only a predicate, a policy, a tenancy
     * initializer, or a hard realm entitlement the caller holds authorizes, and this is where the four
     * are read. The fourth was added 2026-09-23 by owner decision: a realm gate already refuses everyone
     * else at the socket, and without it every policy-less operator-realm resource refused its own
     * operators ({@see RealmEntitlementResourceGate::entitledThroughRealm()}).
     *
     * ## On READ, never at the mount
     *
     * Whether a host's mount carries tenancy, and whether a policy is bound there, are facts about the
     * HOST — so the mount registers and the host boots regardless (AGENTS.md: a check whose answer depends
     * on the host must not throw; the 2026-08-26 event-catalog repair is the shape). The first cut of this
     * gate refused the mount at boot and took `~/Herd/splicewire-app` and `~/Herd/audiostud` down with
     * it; this is the corrected shape, and {@see UngatedResourceReadAudit} is the
     * advisory that tells a host which mounts would answer 403 before a caller finds out.
     *
     * ## What the deny honours
     *
     * `authorize('viewAny', model)` rather than a bare 403: with no policy bound that is deny-by-default
     * (no ability answers), but a `Gate::before` superuser — the flagship's Root — still reads, which is
     * the semantics every other verb on this controller already has. A did-not-look reading (`null` from
     * either probe — a base that cannot be built, a backing with no model) never denies; the audit counts
     * it. The checks run cheapest-first: a bound policy or a tenancy initializer settles it before the
     * base query is ever constructed.
     */
    protected function denyUngatedRead(Request $request, ParticleResource $resource): void
    {
        ResourceReadGuard::forApp()->inspectRead($resource, $request)->authorize();
    }

    protected function relativeBaseQuery(Request $request): mixed
    {
        [$relative, $via] = $this->relativeContext($request);

        if ($relative === null || $via === null) {
            return null;
        }

        if ($via instanceof Closure) {
            $resource = $this->particleResource($request);

            return $via($relative, $this->queryableBacking($resource, $request)->query([]));
        }

        return $relative->{$via}()->getQuery();
    }

    /**
     * A fresh model with its inverse pre-associated to the bound relative, for a relative CREATE — or null
     * when there is no relative, or the `via:` resolves to a scope callback (which cannot auto-associate). The
     * relation-name form uses `$relative->{via}()->make()` so the FK is stamped structurally at save.
     */
    protected function newRelativeModel(Request $request): ?Model
    {
        [$relative, $via] = $this->relativeContext($request);

        if ($relative === null || ! is_string($via)) {
            return null;
        }

        return $relative->{$via}()->make();
    }

    /**
     * Persist through the beam write pipeline: WriteGate authorize → persist → after-hook → emit.
     *
     * `$request` is OPTIONAL and additive (an extending controller calling this off-route passes none): when
     * given, the payload is first stripped of the bound relative's structural key columns
     * ({@see withoutStructuralColumns()}), so a relative mount's association can never be overwritten from
     * the body.
     */
    protected function writeParticle(ParticleResource $resource, Model $model, mixed $input, mixed $actor, ?Request $request = null): Model
    {
        $attributes = ($payloadBacking = $resource->backing($request)) instanceof AcceptsPayloadWrites
            ? $payloadBacking::payload($input) : $this->toAttributes($input);

        if ($request !== null) {
            $attributes = $this->withoutStructuralColumns($request, $attributes);
        }

        $backing = $resource->backing($request);
        $gate = $backing instanceof UsesActorOwnership && get_class($this->writer->gate()) === GateWriteGate::class
            ? new PolicyWriteGate(Gate::getFacadeRoot(), $resource->policy)
            : $this->writer->gate();
        $writer = $backing instanceof SuppliesParticleWriter
            ? $backing->writer($gate)
            : $this->writer;

        // agreements 05: the pipeline's RequirementAdmissionStage asks this right after the write gate, so a create or
        // update the gate refuses is a 403 and an admitted one with outstanding Requirements is a 428, before validation.
        $requirement = new WriteRequirement(
            $resource->writeBehavior(),
            $model->exists ? $model : null,
            $request === null ? [] : $this->submittedRequirementMembers($resource, $request),
            $actor,
            is_string($resource->input) ? $resource->input : null,
        );

        // ai-maturity-angle 03 ruling 1: the write carries this resource's key, so its `{resource}.persisted` event is
        // named for this resource even when another resource shares the model.
        return $writer->requiring($requirement)->forResource($resource->key)
            ->write($model, $attributes, $actor, $this->afterHook($resource, $input));
    }

    /**
     * agreements 05 (ADR-0247 amendment): ask the requirements plane about a resource read or delete, AFTER the verb's
     * own ability, and refuse with the declared 428 body. Resolved through the container rather than injected, so a
     * controller that extends this one keeps its constructor.
     *
     * @throws HttpResponseException 428 with {@see \Splicewire\Beam\Agreements\Data\RequirementRefusalData}
     */
    protected function admitRequirements(string $behavior, mixed $subject, ParticleResource $resource, Request $request): void
    {
        $refusal = app(RequirementAdmission::class)->inspect(
            app(ActorPort::class)->actor(),
            $behavior,
            $subject,
            $this->submittedRequirementMembers($resource, $request),
            is_string($resource->input) ? $resource->input : null,
        );

        if ($refusal !== null) {
            throw new HttpResponseException(response()->json($refusal->toArray(), 428));
        }
    }

    /** @return array<string, \Splicewire\Beam\Agreements\Data\AgreementMemberData> */
    protected function submittedRequirementMembers(ParticleResource $resource, Request $request): array
    {
        return app(RequirementAdmission::class)->submittedMembers(
            is_string($resource->input) ? $resource->input : null,
            $request->all(),
        );
    }

    /**
     * Strip the bound relative's own key columns from a write payload (api-surface-coherence 65).
     *
     * {@see createParticle()} states the relative-mount contract in its own comment — *"the FK is set from
     * the bound parent — structural association, never a forgeable body field"* — and until this method
     * existed that was true only by accident, of resources whose `input:` DTO happened not to name the FK.
     * A resource declaring `input: null` routes the RAW request through {@see toAttributes()}, which
     * snake-maps EVERY body key onto the model; the live `media` particle's `model_type`/`model_id`
     * (`uuidMorphs`) were settable that way, on the relative mount as well as the flat one, overwriting the
     * association `newRelativeModel()` had just made. Measured, not reasoned about.
     *
     * So the guarantee is enforced where it is stated — at the mount — rather than delegated to each
     * resource's DTO. It is deliberately unconditional: the columns are dropped whatever declared them, a
     * DTO included. A resource that wants its FK settable from a body has no business being mounted
     * relatively, and a caller that sends one gets it ignored rather than a 422 — the body field is not
     * *invalid*, it is *not part of the surface*, exactly as `id` already is.
     *
     * Only the relation-name `via:` form has key columns to protect; a scope callback `via:` never
     * auto-associated (see {@see newRelativeModel()}), so there is nothing structural to defend and the
     * payload passes through untouched.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    protected function withoutStructuralColumns(Request $request, array $attributes): array
    {
        [$relative, $via] = $this->relativeContext($request);

        if ($relative === null || ! is_string($via)) {
            return $attributes;
        }

        $relation = $relative->{$via}();
        $columns = [];

        if ($relation instanceof MorphOneOrMany) {
            $columns[] = $relation->getMorphType();
        }

        if ($relation instanceof HasOneOrMany) {
            $columns[] = $relation->getForeignKeyName();
        }

        foreach ($columns as $column) {
            // `getMorphType()`/`getForeignKeyName()` may come back table-qualified depending on how the
            // relation was built; the payload is keyed by bare column name.
            unset($attributes[$column], $attributes[Str::afterLast($column, '.')]);
        }

        return $attributes;
    }

    /**
     * The subject `{id}`, read BY NAME off the route — never trusted from the positional method argument.
     *
     * Laravel splices route parameters into a controller action POSITIONALLY (only class-typed params are
     * matched by type; the rest are `array_values`'d in declaration order). Under a relative mount
     * (`/sellers/{seller}/items/{id}`) the FIRST route parameter is the bound relative, so it — not the
     * subject — lands in `$id`. The failure is silent rather than loud: `findOrFail()` unwraps a bound Model
     * to its key, and the relative base query keeps the result inside the parent's own set, so the request
     * answers **200 with the wrong record** (and `destroy` deletes it). Reading the parameter by name makes
     * the arity of the mount irrelevant — a standalone and a relative mount resolve identically.
     *
     * Falls back to the passed argument when the route carries no `{id}` (an extending controller calling
     * `show()`/`findParticle()` directly, off-route), and unwraps a Model either way.
     */
    protected function subjectId(Request $request, mixed $id): string
    {
        $named = $request->route()?->parameter(static::SUBJECT);

        $subject = $named ?? $id;

        return $subject instanceof Model ? (string) $subject->getKey() : (string) $subject;
    }

    protected function findParticle(ParticleResource $resource, string $id, ?Request $request = null): Model
    {
        // Relative mount (HTTP-02): resolve the `{id}` THROUGH the bound relative when present, so a
        // show/update/destroy can only reach a child hanging off the bound parent — a cross-parent id
        // 404s (never resolves). Absent a relative, `$query` is the unscoped base — today's exact code path.
        $query = ($request !== null ? $this->relativeBaseQuery($request) : null)
            ?? $this->queryableBacking($resource, $request)->query([]);

        // Row-level READ authorization for CRUD subject resolution (ADR-0156 §83 — the `scope`
        // closure), plus the declared `includes` and `routeKey`. Operations use the same collaborator
        // through `forOperation()`: an explicit operation scope may omit actor-relative list admission,
        // but the full read scope remains the fail-closed population boundary.
        //
        // The BASE query stays here: only this path can have a bound relative, and reading one needs the
        // Request the subject port deliberately refuses.
        // ADR-0230 / EP-34: addressing an id (including through a relation) must not bypass
        // the same guest population boundary used by the list endpoint.
        $request ??= app(Request::class);
        $query = app(ParticleListQuery::class)->publicScoped($query, $resource, $request);

        // The scope receives the same route realm the list hands it, so list and record agree.
        return (new ResourceRecordLookup)->within($resource, $query, $id, realm: ParticleListQuery::routeRealm($request));
    }

    /**
     * The parsed, VALIDATED input: the resource's input DTO via `validateAndCreate` (so its rules — a
     * spatie `rules()` method or inferred from types — run and reject with 422), else the raw request.
     *
     * A validation failure is rendered as the STANDARD Laravel JSON 422 envelope
     * (`{ message, errors: { field: [msg…] } }`, byte-identical to what a FormRequest returns) so a JS
     * client can surface per-field errors and `assertJsonValidationErrors` passes — regardless of the
     * host's `shouldRenderJsonWhen` config, which would otherwise redirect a `web`-group write. We rethrow
     * a `ValidationException` whose `response` is that JSON 422: the host's exception handler renders the
     * carried response verbatim (never the redirect branch, never an app envelope wrapper), so every
     * particle write resource gets the standard shape without an app binding. The success path is untouched.
     */
    protected function parseInput(ParticleResource $resource, Request $request): mixed
    {
        if ($resource->backing($request) instanceof AcceptsPayloadWrites) {
            $resource->backing($request)::assertInput($request->all());
        }

        if ($resource->input === false) {
            $this->rejectInput($resource, $request);

            return $request;
        }

        if ($resource->input === null) {
            return $request;
        }

        try {
            return $resource->input::validateAndCreate($request);
        } catch (ValidationException $e) {
            // A coded refusal (localization 21; REVIEW-B8 B1) keeps its `codes` beside Laravel's {message, errors}.
            // That's additive, the shape of CodedValidationErrorData. A plain one keeps exactly Laravel's two members.
            $body = ['message' => $e->getMessage(), 'errors' => $e->errors()];
            if ($e instanceof CodedValidationException && $e->codes() !== []) {
                $body['codes'] = $e->codes();
            }

            throw new HttpResponseException(new JsonResponse($body, $e->status));
        }
    }

    /**
     * `input: false` — the resource accepts NOTHING through the generic write pipeline, and says so.
     *
     * The REST twin of {@see ParticleOperationController::rejectInput()},
     * built by api-surface-coherence 69 so the two particle axes share one three-state `input:` rather than
     * the op axis having a state the resource axis cannot spell. Before it existed the resource axis was
     * `?string`: a create whose every attribute is server-derived had no way to say so, so it declared
     * `null` and {@see toAttributes()} snake-mapped the raw body onto the model AFTER the `prepare()` hook
     * had force-filled the derived values — the body winning, silently.
     *
     * That was not a tidiness question. Probe-verified 2026-08-28 on `seller-repo-authorizations`
     * (`laravel-beam-market-packages`): a Seller could POST `status`/`repos`/`seller_id` and mint an
     * ACTIVE GitHub repo authorization, for a repo they do not own or attributed to another Seller,
     * skipping the install handshake `BeginSellerRepoAuthorization` exists to run. `SubmitListingForReview`
     * gates on exactly that row.
     *
     * `withoutStructuralColumns()` does NOT cover this: it is a relative-mount guard and no-ops on a flat
     * mount, which is what that resource is.
     *
     * Rejection rather than silent stripping, for the op axis's own reason: a body sent to a surface that
     * accepts none is a caller who believes something false about the contract, and a 422 naming the keys is
     * the only answer that corrects them.
     */
    protected function rejectInput(ParticleResource $resource, Request $request): void
    {
        $source = match (true) {
            $request->isJson() => (array) $request->json()->all(),
            default => $request->post(),
        };

        $unexpected = array_keys($source);

        if ($unexpected === []) {
            return;
        }

        // localization 21: a coded refusal. The response keeps its shape (`message`, and `errors` with one string per
        // field) byte-identical in English, and gains `codes` beside it, as CodedValidationErrorData carries them.
        $error = ParticleRequestError::ResourceAcceptsNoInput;
        $message = $error->message(['resource' => $resource->key]);

        throw new HttpResponseException(
            new JsonResponse(
                [
                    'message' => $message,
                    'errors' => array_fill_keys($unexpected, $message),
                    'codes' => array_fill_keys($unexpected, [$error->code()]),
                ],
                422,
            ),
        );
    }

    /**
     * Map the parsed input to model columns — delegated to {@see ModelAttributeMapper}, the ONE mapper
     * this transport shares with {@see ParticleFrameResourceHandler} and the hosts' Frame handlers.
     *
     * This method was one of four near-identical copies of that map. Two behaviours changed when they
     * collapsed, both toward the majority spelling: a `Data` input that declares no write map is now
     * snake-cased like any other body instead of being returned raw from `toArray()`, and its `id` is
     * dropped like any other body's. Both were controller-local divergences, not decisions.
     *
     * @return array<string, mixed>
     */
    protected function toAttributes(mixed $input): array
    {
        return ModelAttributeMapper::map($input);
    }

    /** The after-persist relation-sync hook bound to this write's input, or null when none is declared. */
    protected function afterHook(ParticleResource $resource, mixed $input): ?Closure
    {
        if ($resource->afterWrite === null) {
            return null;
        }

        return fn (Model $model) => ($resource->afterWrite)($model, $input);
    }

    /**
     * Project a single record to its typed Data and wrap it in the response envelope (`200`, or `201` when
     * `$created`).
     */
    protected function respond(ParticleResource $resource, Model $model, Request $request, bool $created = false): Responsable
    {
        $model->refresh();
        if ($resource->includes !== []) {
            $model->load($resource->includes);
        }

        $ctx = ReadContext::detail($resource->includes, $request->user());
        $ctx->publicProjection = ReadContext::projectsPublic($request, $resource->key);
        $ctx->resource = $resource->key;
        $data = $this->projectRecord($resource, $model, $ctx, $this->facets($request));

        $backing = $resource->backing();
        if ($backing instanceof EnrichesProjectedRecords) {
            $data = $backing->enrich([$data], $request->user())[0];
        }

        return $created ? $this->envelope->created($data) : $this->envelope->item($data);
    }

    /**
     * Project one record to its typed Data: the resource's DECLARED Data class when it names one (the
     * extension tier, e.g. `SiloData`), else the hydrator resolves it off beam's `#[ParticleResource]`
     * registry (ADR-0156: the record → Data-class map is read straight from the registry, not a port).
     *
     * Then every package that CONTRIBUTES a slice of this resource's projection folds its slice on
     * ({@see ContributionProjector::apply()}) — the same helper Frame's twin projection path calls, so
     * a contributed key is on the wire identically over both transports. Inert (identity) for a resource
     * nobody contributes to, which is all but a handful estate-wide.
     *
     * ⚠️ This fires on the LIST path too (`index()` maps it over the page), so the value arm is a
     * per-row call site. That is a known, accepted cost of this seam rather than an oversight: it was
     * disposed of explicitly (ticket 04), and the includes arm — folded upstream in
     * {@see ParticleResourceRegistry::get()} and {@see ParticleListQuery} — is what keeps the slice's
     * RELATIONS off the per-row path.
     *
     * @param  array<string, mixed>  $filters  the opaque facet bag; it is what carries `filter[period]`
     *                                         to a contribution, because the `ReadContext` provably
     *                                         cannot (ticket 05 §A3).
     */
    protected function projectRecord(ParticleResource $resource, Model $model, ReadContext $ctx, array $filters = []): Data
    {
        // ADR-0230: a guest (null actor) receives the Public Read's fields and nothing more. When the Public
        // Read names the resource's OWN read projection — the "may be its own" case, every projected field is
        // public (audiostud listen-songs) — the normal projection already IS the guest's and runs unchanged,
        // including its `project()` convention. A narrower Public Read Data class is projected from the record
        // directly. A signed-in reader keeps the normal projection, unless their own read was refused and they read
        // through the public floor (ADR-0230 0230-…md:68-69; $ctx->publicProjection): then they receive what a guest would.
        $guestPublicRead = ($ctx->actor === null || $ctx->publicProjection)
            && $resource->publicRead !== null
            && $resource->publicRead !== $resource->data;

        $data = $guestPublicRead
            ? $resource->publicRead::from($model)
            : ($resource->project !== null
                ? ($resource->project)($model)
                : ($resource->data !== null
                    ? ($resource->backing() instanceof ProjectsPayload
                        ? $resource->backing()::project($resource, $model)
                        : $resource->data::from($model))
                    : $this->hydrator->project($model, $ctx)));

        return $this->contributions()->apply($resource->key, $data, $model, $ctx, $filters);
    }

    /**
     * The shared contribution fold, resolved off the container so a host (or a test) with no
     * contribution registry bound gets an inert projector rather than a resolution error.
     */
    protected function contributions(): ContributionProjector
    {
        return new ContributionProjector(
            app()->bound(ResourceContributionRegistry::class)
                ? app(ResourceContributionRegistry::class)
                : new ResourceContributionRegistry
        );
    }

    /**
     * The request's opaque `filter[...]` bag — forwarded verbatim to a contribution's arms. Beam does not
     * interpret it; the same bag a {@see StreamsRecords} backing is
     * already handed.
     *
     * @return array<string, mixed>
     */
    protected function facets(Request $request): array
    {
        return (array) $request->input('filter', []);
    }
}
