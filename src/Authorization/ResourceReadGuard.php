<?php

namespace Splicewire\Beam\Authorization;

use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Rushing\PermissionCascade\Authorization\CredentialScopeGate;
use Rushing\PermissionCascade\Authorization\CredentialScopeRefusal;
use Rushing\PermissionCascade\Facades\PermissionNamer;
use Splicewire\Beam\Frame\ParticleResourceActions;
use Splicewire\Beam\Http\Particle\ParticleController;
use Splicewire\Beam\Http\Particle\ParticleOperationController;
use Splicewire\Beam\Particle\Backing\QueriesRecords;
use Splicewire\Beam\Particle\ParticleListQuery;
use Splicewire\Beam\Particle\ParticleResource;
use Splicewire\Beam\Particle\ParticleResourceRegistry;
use Splicewire\Beam\Read\ReadContext;
use Splicewire\Beam\Realm\RealmEntitlementResourceGate;
use Splicewire\Beam\Surface\RuntimeCorroborator;
use Throwable;

/** Reads policy, tenancy, declaration-derived row boundaries and hard realm entitlements without executing the query. */
class ResourceReadGuard
{
    /** ADR-0230: opt into the public floor only after inspecting this visitor's actual read. */
    public function bindReadContext(ParticleResource $resource, Request $request): ReadContext
    {
        $verdict = $this->inspectReadFor($resource, $request, $request->user());
        if ($verdict->denied() && $resource->publicRead === null) {
            $verdict->authorize();
        }
        $context = new ReadContext(actor: $request->user(),
            publicProjection: $request->user() === null || $verdict->denied(), resource: $resource->key);
        $request->attributes->set(ReadContext::class, $context);

        return $context;
    }

    /**
     * ADR-0230 (0230-…md:68-69): a signed-in reader whose own read of a RECORD was refused (the model policy's `view`)
     * still receives what the Public Read gives a guest. Binds the public floor for this request, so the record is looked
     * up again inside the Public Read's scope and projected through its Data class. Only a resource that declares a
     * Public Read has a floor; the caller refuses otherwise.
     */
    public function bindPublicFloor(ParticleResource $resource, Request $request): ReadContext
    {
        $context = new ReadContext(actor: $request->user(), publicProjection: true, resource: $resource->key);
        $request->attributes->set(ReadContext::class, $context);

        return $context;
    }

    public function authorizeReadContext(ParticleResource $resource, Request $request): void
    {
        $verdict = $this->inspectReadFor($resource, $request, $request->user());
        if ($verdict->denied() && $resource->publicRead !== null
            && ReadContext::projectsPublic($request, $resource->key)) {
            return;
        }
        $verdict->authorize();
    }

    public static function forApp(): self
    {
        return new self;
    }

    /** Inspect the declared read boundary before caller filters or record selection can narrow it. */
    public function inspectRead(ParticleResource $resource, Request $request): Response
    {
        return $this->inspect($resource, $request, Gate::getFacadeRoot(), $request->user());
    }

    /**
     * The same decision as {@see inspectRead()}, asked for a NAMED actor rather than the ambient one — so
     * a surface that offers a resource ({@see ResourceVisibility::listable()}: the nav, the realm
     * dashboard's cards, the registry) answers from this boundary instead of a parallel rule. A null
     * actor is a guest: every Gate arm is asked of nobody.
     */
    public function inspectReadFor(
        ParticleResource $resource,
        Request $request,
        ?Authenticatable $actor,
        ?string $mountedRealm = null,
    ): Response {
        return $this->inspect($resource, $request, Gate::forUser($actor), $actor, $mountedRealm);
    }

    /**
     * The read ability a MODEL-backed declaration names (ux-walkthrough UX-08c), or null. A model-backed resource that
     * declares an ability string as its `policy` is read-gated by it on top of its model's policy: the resource is a
     * narrower view than the model, as the beam-ux diagnostics are over the entries model every member reads. A
     * class-string `policy` (the model-backed idiom, `UserPolicy::class`) is a policy, never an ability, and asked as one
     * it would refuse everyone. A model-less declaration uses this same ability string as its read gate; every handler
     * path must ask it again after the socket admission rather than treating the missing model as a missing decision.
     *
     * `$declared` is the ability as a caller already holds it, when that is not the declaration's own: a realm-projected
     * frame definition whose overlay sets `policy` ({@see ResourceVisibility::readable()}, herd-frame-convergence 17
     * Q1b). Null reads the declaration's `policy`, as every other caller does.
     */
    public function declaredReadAbility(
        ParticleResource $resource,
        ?string $realm = null,
        ?Request $request = null,
        ?string $declared = null,
    ): ?string {
        $ability = $declared ?? (string) $resource->policy;

        if ($ability === '' || class_exists($ability)) {
            return null;
        }

        $defaults = ($request?->route() instanceof Route) ? $request->route()->defaults : [];
        $realm ??= is_string($defaults[ParticleOperationController::REALM] ?? null)
            ? $defaults[ParticleOperationController::REALM]
            : null;
        $routeOverrides = $defaults[ParticleOperationController::ABILITY_OVERRIDES] ?? null;
        if (($defaults[ParticleController::RESOURCE] ?? null) === $resource->key
            && ($defaults[ParticleOperationController::REALM] ?? null) === 'tenant'
            && ! is_array($routeOverrides)) {
            // A matched tenant CRUD route's own empty map is authoritative too; never
            // borrow an editor route's map merely because it was registered first.
            $routeOverrides = [];
        }

        return app(ParticleResourceActions::class)->effectiveResourceReadAbility(
            $resource->key,
            $ability,
            $realm,
            is_array($routeOverrides) ? $routeOverrides : null,
        );
    }

    /**
     * Does the actor hold the declared read ability, when one is declared? Every read path asks this, through
     * {@see inspect()} or directly: the list, the detail, the filters and {@see ResourceVisibility::listable()}.
     */
    public function inspectDeclaredAbility(
        ParticleResource $resource,
        GateContract $gate,
        ?Request $request = null,
        ?string $realm = null,
    ): Response {
        $ability = $this->declaredReadAbility($resource, $realm, $request ?? app(Request::class));

        if ($ability === null || $gate->allows($ability)) {
            return Response::allow();
        }

        return Response::deny("Reading [{$resource->key}] requires [{$ability}].");
    }

    /** {@see inspectDeclaredAbility()} for a named actor (a null actor is a guest). */
    public function inspectDeclaredAbilityFor(
        ParticleResource $resource,
        ?Authenticatable $actor,
        ?Request $request = null,
        ?string $realm = null,
    ): Response {
        return $this->inspectDeclaredAbility($resource, Gate::forUser($actor), $request, $realm);
    }

    /**
     * ADR-0230 — the guest half, isolated so a read path that gates a SIGNED-IN reader another way (the
     * controller's `show`, a relative-mount `index`, where the row gate is the model policy's `view`) can
     * still refuse a guest a resource with no Public Read without changing anything for a signed-in reader.
     * A null actor is allowed only through a declared Public Read; a non-null actor is allowed here and left
     * to its own path's guard.
     */
    public function inspectGuestReadFor(ParticleResource $resource, ?Authenticatable $actor): Response
    {
        if ($actor !== null) {
            return Response::allow();
        }

        return $resource->publicRead !== null
            ? Response::allow()
            : Response::deny("Reading [{$resource->key}] requires a declared Public Read for a guest.");
    }

    /**
     * The decision a scoped read asks when the guard admits it other than through a narrowed Gate decision, as the
     * coded refusal names it ({@see inspectScopeFor()}).
     */
    public const SCOPE_DECISION = 'beam.resource.read';

    /**
     * The names a scoped token carries to read `$resource` (fleet ADR 0006 C2, credential-scope 07 R1): the resource's
     * own `{key}.view`, and its model's derived `{model}.view` (plus `{model}.{id}.view` for one persisted record), the
     * name a model policy's `view` / `viewAny` derives. Every particle resource's `{key}.view` is offered to the widest
     * token set ({@see \Splicewire\Beam\BeamServiceProvider}).
     *
     * @return list<string>
     */
    public function readNames(ParticleResource|string $resource, ?Model $record = null): array
    {
        if (is_string($resource)) {
            $resource = app(ParticleResourceRegistry::class)->find($resource) ?? $resource;
        }
        $key = is_string($resource) ? $resource : $resource->key;
        $names = ["{$key}.view"];
        $model = $record !== null ? $record::class : (is_string($resource) ? null : $resource->modelClass());

        if (is_string($model) && is_subclass_of($model, Model::class)) {
            $names[] = PermissionNamer::assemble($model, 'view');

            if ($record !== null && $record->exists) {
                $names[] = PermissionNamer::assemble($record, 'view');
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * The SCOPE half of a read the guard admits without a narrowed Gate decision (fleet ADR 0006 rule 1, Option 3:
     * reads fail closed too; credential-scope 07 R1). A `ResourceReadPolicy`, a tenancy or declared row scope, a policy
     * with no `viewAny`, a hard realm entitlement or an `entitlement:` read gate admits a reader without asking any
     * name, so under a scoped credential the token must also carry one of {@see readNames()}. Allows when no scope
     * governs `$actor` (a session, a `*` token, a guest, another principal). Never grants: the caller's own admission
     * is the principal half.
     *
     * Asked by {@see inspect()} and by every read path that does not reach it: a relative-mount list, a bespoke Frame
     * handler (`SavedFilterResourceHandler`, tower's `ConduitResourceHandler`, beam-commerce's `BillingLedgerHandler`),
     * `GET /me`.
     */
    public function inspectScopeFor(ParticleResource|string $resource, ?Authenticatable $actor, ?Model $record = null): Response
    {
        $scope = app(CredentialScopeGate::class);

        if ($actor === null || ! $scope->scopes($actor)) {
            return Response::allow();
        }

        $names = $this->readNames($resource, $record);

        return $scope->permitsAny($names)
            ? Response::allow()
            : CredentialScopeRefusal::notCarried(self::SCOPE_DECISION.':'.(is_string($resource) ? $resource : $resource->key), $names);
    }

    /**
     * {@see inspectScopeFor()} for a read path whose only other question is the declared read ability (a relative-mount
     * list): a declared Gate ability already names the read; otherwise the scope must carry {@see readNames()}.
     */
    public function inspectScopeUnlessDeclared(ParticleResource $resource, Request $request, ?string $realm = null): Response
    {
        return $this->declaredAbilityNames($this->declaredReadAbility($resource, $realm, $request))
            ? Response::allow()
            : $this->inspectScopeFor($resource, $request->user());
    }

    /** {@see inspectScopeFor()} for the request's own reader, thrown as the coded 403 when refused. */
    public function authorizeScopedRead(ParticleResource|string $resource, ?Model $record = null, ?Request $request = null): void
    {
        $this->inspectScopeFor($resource, ($request ?? request())->user(), $record)->authorize();
    }

    /**
     * Does a declared read ability NAME the read for a scoped token? A Gate ability is narrowed by the credential-scope
     * gate (its own name, or what the registry names for it); an `entitlement:` ability is answered principal-only
     * (ADR 0006 C4), so a read admitted by it alone still asks {@see readNames()}.
     */
    private function declaredAbilityNames(?string $ability): bool
    {
        return $ability !== null && ! str_starts_with($ability, CredentialScopeGate::ENTITLEMENT_PREFIX);
    }

    private function inspect(
        ParticleResource $resource,
        Request $request,
        GateContract $gate,
        ?Authenticatable $actor,
        ?string $mountedRealm = null,
    ): Response {
        [$verdict, $named] = $this->admission($resource, $request, $gate, $actor, $mountedRealm);

        if ($verdict->denied() || $named) {
            return $verdict;
        }

        return $this->inspectScopeFor($resource, $actor);
    }

    /**
     * The principal half of {@see inspect()}, and whether the admission went through a Gate decision the credential
     * scope narrows (a non-entitlement declared read ability, or `viewAny` on the model's policy). An admission that did
     * not is completed by {@see inspectScopeFor()}.
     *
     * @return array{0: Response, 1: bool}
     */
    private function admission(
        ParticleResource $resource,
        Request $request,
        GateContract $gate,
        ?Authenticatable $actor,
        ?string $mountedRealm = null,
    ): array {
        // ADR-0230: a guest reads a resource only through its declared Public Read. A null actor is refused a
        // resource that declares none, overriding whatever the route middleware let through and whatever the
        // resource's readPolicy or model policy would answer; a declared Public Read admits the guest here and
        // the read pipeline narrows the rows and fields to it (ParticleListQuery, ParticleController::projectRecord).
        // A signed-in reader is untouched and keeps the existing guard below.
        if ($actor === null) {
            return [$resource->publicRead !== null
                ? Response::allow()
                : Response::deny("Reading [{$resource->key}] requires a declared Public Read for a guest."), true];
        }

        $declared = $this->inspectDeclaredAbility($resource, $gate, $request, $mountedRealm);
        if ($declared->denied()) {
            return [$declared, true];
        }
        $named = $this->declaredAbilityNames($this->declaredReadAbility($resource, $mountedRealm, $request));

        // A bound policy with viewAny and the resource's scope are CONJUNCTIVE (integrator ruling 2026-10-10 02:43Z):
        // the policy says which actors may list, while tenancy / a declared predicate / a hard realm entitlement says
        // which population they may list. Neither can replace the other. A policy WITHOUT viewAny keeps the existing
        // pass, exactly as ResourceVisibility::listable() reads it; that residual open list remains ratcheted
        // (`model-backed-open-list`), never silent.
        $policyBound = $this->policyBound($resource);
        $policyRequiresViewAny = $resource->readPolicy !== null
            || ($policyBound === true && $this->policyHasViewAny($resource));

        if ($policyRequiresViewAny) {
            $policy = $resource->readPolicy !== null
                ? app($resource->readPolicy)->inspect($actor, $resource, $request)
                : $gate->inspect('viewAny', $resource->modelClass());

            if ($policy->denied()) {
                return [$policy, true];
            }

            // `viewAny` on the model's policy is a Gate decision the credential scope narrows; a ResourceReadPolicy is not.
            $named = $named || $resource->readPolicy === null;
        }

        if ($resource->readBoundary === ParticleResource::READ_BOUNDARY_GLOBAL) {
            if (! $policyRequiresViewAny && $this->declaredReadAbility($resource) === null) {
                return [Response::deny("Reading [{$resource->key}] requires a declared authority for its global boundary."), true];
            }

            return [Response::allow(), $named];
        }

        if ($resource->readPolicy === null && $policyBound === true && ! $policyRequiresViewAny) {
            return [Response::allow(), $named];
        }

        $route = $request->route();
        if ($route instanceof Route) {
            $middleware = [];
            foreach ([...$route->middleware(), ...app('router')->gatherRouteMiddleware($route)] as $entry) {
                $middleware[] = is_string($entry) ? $entry : (is_object($entry) ? $entry::class : (string) json_encode($entry));
            }
            if (self::suppliesScope($middleware)) {
                return [Response::allow(), $named];
            }
        }

        // A throw while building the authorization bases is not a scope: it used to read as null and ALLOW. It is
        // reported, and the read falls through to the realm entitlement and viewAny.
        try {
            $scoped = $this->narrowed($resource, $request);
            $built = true;
        } catch (Throwable $e) {
            report($e);
            $scoped = false;
            $built = false;
        }
        if ($scoped !== false) {
            // A narrowed population is a boundary, not caller authority. Preserve explicit resource/model
            // policies and Gate::before, but never let a WHERE clause authenticate an otherwise ungated read.
            // A hard realm entitlement is authority too: the scope narrows what it authorized, never cancels it.
            if ($policyRequiresViewAny || $this->declaredReadAbility($resource) !== null
                || app(RealmEntitlementResourceGate::class)->entitledThroughRealm($resource->key, $gate, $mountedRealm)) {
                return [Response::allow(), $named];
            }

            return [$gate->inspect('viewAny', $resource->modelClass()), true];
        }

        // A DECLARED scope is the boundary (integrator ruling c353ac01, 16:13Z): its privileged branch may return every
        // row (BaseModelPolicy::scopeForUser() for an unqualified `.view` holder, a host scope for its owner), and that
        // empty WHERE is the scope's own decision. Authority has already passed above; the declaration is read from the
        // resource, never by running the scope as anyone else. A boundary that threw is not admitted by its declaration.
        if ($built && $policyRequiresViewAny && $this->declaresScope($resource)) {
            return [Response::allow(), $named];
        }

        // A hard realm entitlement the caller holds: the realm gate has already refused everyone else at
        // the socket, so this population is exactly what the caller was authorized for.
        if (app(RealmEntitlementResourceGate::class)->entitledThroughRealm($resource->key, $gate, $mountedRealm)) {
            return [Response::allow(), $named];
        }

        if ($policyRequiresViewAny) {
            return [Response::deny("Reading [{$resource->key}] requires a tenant, declared row, or realm-entitlement scope."), true];
        }

        return [$gate->inspect('viewAny', $resource->modelClass()), true];
    }

    /**
     * Does the resource DECLARE a row scope? Read from the declaration, never by executing it: the Data class's `scope()`
     * convention or an explicit `scope` closure. A data-filters Query class's own `baseQuery()` is NOT a declaration: an
     * override that returns the bare model query is structurally indistinguishable from one that narrows, and viewAny
     * cannot borrow it (FilterVariantExecutionTest, integrator ruling 02:43Z).
     */
    public function declaresScope(ParticleResource $resource): bool
    {
        return $resource->scope !== null;
    }

    /** Whether the policy bound to the resource's model declares a viewAny ability. */
    public function policyHasViewAny(ParticleResource $resource): bool
    {
        $model = $resource->modelClass();
        $policy = $model !== null ? Gate::getPolicyFor($model) : null;

        return $policy !== null && method_exists($policy, 'viewAny');
    }

    /**
     * Null means this environment could not answer: the backing cannot query, or building the declared authorization
     * bases threw. The doctor reads that null as "unread". The READ does not: {@see inspect()} reports the throw and asks
     * viewAny instead of allowing (build.qa, follow-on to row 51a71469).
     */
    public function scoped(ParticleResource $resource, ?Request $request = null): ?bool
    {
        try {
            return $this->narrowed($resource, $request);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Whether the resource's declared authorization narrows its rows; null when the backing cannot query, so there is
     * nothing to scope. Throws when the authorization bases cannot be built.
     */
    private function narrowed(ParticleResource $resource, ?Request $request): ?bool
    {
        if (! $resource->backing() instanceof QueriesRecords) {
            return null;
        }

        $connection = $this->probeConnection($resource);
        if ($connection->transactionLevel() === 0) {
            return $this->buildNarrowed($resource, $request);
        }

        // inspect() deliberately reports a broken authorization probe and fails closed. On PostgreSQL, catching the
        // query error inside the caller's transaction without first rolling back a savepoint leaves that transaction
        // aborted (25P02), so an authorization question poisons unrelated work. Laravel's nested transaction creates
        // and rolls back exactly that savepoint, then rethrows for inspect()/scoped() to keep their documented answer.
        return $connection->transaction(fn (): ?bool => $this->buildNarrowed($resource, $request));
    }

    private function probeConnection(ParticleResource $resource): Connection
    {
        $model = $resource->modelClass();

        return $model !== null && is_a($model, Model::class, true)
            ? (new $model)->getConnection()
            : DB::connection();
    }

    private function buildNarrowed(ParticleResource $resource, ?Request $request): ?bool
    {
        if (! $resource->backing() instanceof QueriesRecords) {
            return null;
        }
        $bases = app(ParticleListQuery::class)->authorizationBases($resource, $request ?? Request::create('/'));
        foreach ($bases as $builder) {
            // GLOBAL scopes are not authorization (review-r1, build.qa): SoftDeletes' `deleted_at is null` or a type
            // discriminator put a where on the base and read as "narrowed", so the list skipped viewAny. Only the
            // resource's own declared scope and its data-filter authorization count; tenancy is the route allowance.
            $base = $builder instanceof EloquentBuilder ? $builder->withoutGlobalScopes()->toBase() : $builder->getQuery();
            if (($base->wheres ?? []) !== [] || ($base->joins ?? []) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Does the declared boundary admit NO row for this caller? True when some authorization base is
     * narrowed, at its top level, by the estate's fail-closed predicate `1 = 0` — what
     * {@see RowAuthorization::apply()} and the cascade's `scopeForUser()` return for an actor holding no
     * view token. The bases are intersected, so one empty base empties the whole population.
     *
     * {@see scoped()} reads structure and counts that predicate as a scope. A scope that admits nothing
     * is a refusal, not an ownership boundary, and it cannot vouch for anything read beside the rows —
     * measured 2026-09-24 at `~/Herd/splicewire-app`: a user holding no permission read `fragments`'
     * filter schema and its silo option LABELS because `where 1 = 0` answered `scoped() === true`.
     * False when the bases cannot be built (the {@see scoped()} null case decides that on its own).
     */
    public function admitsNoRows(ParticleResource $resource, ?Request $request = null): bool
    {
        if (! $resource->backing() instanceof QueriesRecords) {
            return false;
        }
        try {
            $bases = app(ParticleListQuery::class)->authorizationBases($resource, $request ?? Request::create('/'));
        } catch (Throwable) {
            return false;
        }

        foreach ($bases as $builder) {
            $base = $builder instanceof EloquentBuilder ? $builder->toBase() : $builder->getQuery();
            foreach ($base->wheres ?? [] as $where) {
                if (($where['type'] ?? null) === 'raw' && ($where['boolean'] ?? 'and') === 'and'
                    && in_array(preg_replace('/\s+/', '', (string) ($where['sql'] ?? '')), ['1=0', '0=1'], true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Is ANY policy bound for the resource's model? `null` when the backing names no Eloquent model —
     * a backing that streams its own records is outside the row plane this class reads.
     */
    public function policyBound(ParticleResource $resource): ?bool
    {
        $model = $resource->modelClass();

        if ($model === null) {
            return null;
        }

        return Gate::getPolicyFor($model) !== null;
    }

    /**
     * Does this middleware stack supply the scope — i.e. initialize tenancy, so the connection resolves
     * to a tenant schema rather than central? Positively determinable only: an initializer proves `true`,
     * its absence proves nothing about the connection (RuntimeCorroborator's own rule), which is why the
     * read gate pairs it with the two resource-side facts rather than reading it alone.
     *
     * @param  list<string>  $middleware  route or group middleware, resolved or not — the matcher takes
     *                                    aliases (`tenant`), class-strings, and namespace prefixes alike
     */
    public static function suppliesScope(array $middleware): bool
    {
        return RuntimeCorroborator::middlewareMatches($middleware, RuntimeCorroborator::DEFAULT_TENANCY_MIDDLEWARE);
    }
}
