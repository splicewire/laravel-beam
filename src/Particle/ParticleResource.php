<?php

namespace Splicewire\Beam\Particle;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;
use Rushing\Popcorn\Registries\HasRegistryKey;
use Rushing\Popcorn\Registries\Registrars\AttributeRegistrar;
use Rushing\Popcorn\Registries\RegistryKey;
use Schemastud\Frame\Contracts\FrameResourceHandler;
use Schemastud\Frame\Contracts\ResourceFilterProvider;
use Schemastud\Frame\Contracts\ResourceSummaryProvider;
use Schemastud\Frame\Registry\FormMode;
use Schemastud\Frame\Registry\NavMetadata;
use Schemastud\Frame\Registry\ResourceActionDefinition;
use Schemastud\Frame\Registry\ResourceCreateAffordance;
use Schemastud\Frame\Registry\ResourceDefinition;
use Schemastud\Frame\Registry\ResourceLayout;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Agreements\RequirementDeclarations;
use Splicewire\Beam\Agreements\Requires;
use Splicewire\Beam\Authorization\ResourceReadPolicy;
use Splicewire\Beam\Doctor\UndeclaredInputAudit;
use Splicewire\Beam\Filters\BeamResourceFilterProvider;
use Splicewire\Beam\Frame\ParticleResourceActions;
use Splicewire\Beam\Graph\Edges\GraphEdges;
use Splicewire\Beam\Graph\EloquentGraphBacking;
use Splicewire\Beam\Particle\Backing\BackingResolver;
use Splicewire\Beam\Particle\Backing\BindsResource;
use Splicewire\Beam\Particle\Backing\EloquentBacking;
use Splicewire\Beam\Particle\Backing\GraphsRecords;
use Splicewire\Beam\Particle\Backing\ModelResourceIndex;
use Splicewire\Beam\Particle\Backing\ResourceBacking;
use Splicewire\Beam\Summary\BeamResourceSummaryProvider;
use Splicewire\Beam\Write\Contracts\MapsToModelAttributes;

/**
 * The declarative description of a REST resource served by {@see \Splicewire\Beam\Http\Particle\ParticleController}.
 *
 * This is the "controller as data" seam: instead of a hand-rolled controller per resource, a resource
 * declares WHAT it is — its model, its read Data class, its input mapping, its list query scope, its
 * default includes, and its optional write hooks — and the generic {@see ParticleController} runs the
 * canonical index/show/store/update/destroy against it, riding the beam `ParticleWriter` (write) +
 * `ParticleHydrator` (read) + the model's policy (deny-default authorization).
 *
 * Three consumption tiers (increasing bespokeness):
 *   1. **inline** — `Route::particleResource('saved-filters', 'saved_filter')` mounts the generic
 *      controller at conventional routes; the resource lives in {@see ParticleResourceRegistry}. No
 *      controller class.
 *   2. **extension** — a controller `extends ParticleController`, returns its resource from
 *      {@see ParticleController::particleResource()}, inherits the CRUD verbs, and adds bespoke actions
 *      that ride the inherited internals.
 *   3. **frame** — a zero-glue admin resource skips this entirely and declares a Frame `#[ParticleResource]`,
 *      served by the existing generic `FrameResourceController` (a sibling surface over the same
 *      `ParticleWriter`).
 *
 * Glue that would otherwise force a hand-rolled controller is absorbed by the two hooks:
 *   - {@see $prepare} runs on the fresh/loaded model BEFORE the write — for defaults and pre-save
 *     relation association (e.g. `->owner()->associate($user)`) that mass-fill can't set.
 *   - {@see $afterWrite} runs AFTER the write — for relation syncs (`->sync()`, `attachTags`, …).
 *
 * ## Editor/manifest fields (RDU-01 — the expand half of the expand→contract retire)
 *
 * `ParticleResource` is now the ONE class describing an editable, model-backed resource: on top of the
 * REST/runtime core above it carries the optional **manifest** fields ({@see $label}, {@see $form},
 * {@see $editData}, {@see $policy}, {@see $query}, {@see $group}, {@see $icon}, {@see $section},
 * {@see $navOrder}, {@see $routeName}, {@see $layout}, {@see $readOnly}, {@see $deletable},
 * {@see $editable}, {@see $showable}) and can project itself into Frame's agnostic contract via
 * {@see toResourceDefinition()}. These were previously carried by a separate admin-resource subtype,
 * which has since been merged up into this one class and deleted (RDU-01, RDU-07).
 *
 * Two Frame facts, never one (herd-frame-convergence 17): a resource is **addressable** when it declares a read
 * {@see $data} shape ({@see ParticleResourceRegistry::hasAddressableResource()}), and **presented** — shown by
 * navigation, a dashboard or a console — when {@see isPresented()} is true, which is exactly a non-empty
 * {@see $label}; there is no separate switch. An unlabelled typed resource is addressable and not presented; a
 * DTO-less resource is neither, and stays a plain REST particle resource. Beam depends
 * DOWN on frame (ADR-0156), so this class may reference `Schemastud\Frame\*` directly.
 *
 * @api
 */
class ParticleResource implements HasRegistryKey
{
    public const READ_BOUNDARY_GLOBAL = 'global';

    /**
     * The key this declaration registers under — {@see $key}, verbatim.
     *
     * This is the self-keying seam the registry kernel provides for exactly this entry (registry-kernel
     * ticket 01 D2 names `$resource->key` as one of its three exemplars), and what lets
     * {@see AttributeRegistrar} fill
     * {@see ParticleResourceRegistry} from a `#[ParticleResource]` scan without the kernel deriving a
     * key from a class name — which it refuses to do, loudly, rather than guessing (ticket 53).
     */
    public function registryKey(): RegistryKey|string
    {
        return $this->key;
    }

    /**
     * @param  string  $key  the registry key AND the data-filters resource key the list query rides
     *                       (`DataFilter::query($key)`), e.g. `'silo'`
     * @param  ResourceBacking|class-string  $backing  WHAT backs this resource — a
     *                                                 {@see ResourceBacking} (instance or class-string, resolved at
     *                                                 request time) or an Eloquent model class-string, which is
     *                                                 wrapped in {@see EloquentBacking}. One polymorphic slot,
     *                                                 replacing the `model` / `source` / `sourceKind` triple and its
     *                                                 `model` XOR `source` contract (ticket 11). The ordinary case
     *                                                 still reads `backing: Silo::class`; only a resource whose rows
     *                                                 are not one plain model names a backing class.
     * @param  class-string|null  $data  the read/output spatie Data class; null ⇒ the hydrator resolves it
     *                                   off beam's `#[ParticleResource]` registry (record → its projection class)
     * @param  class-string|false|null  $input  the input spatie Data DTO — it declares
     *                                          {@see MapsToModelAttributes} and its
     *                                          `toModelAttributes()` maps the request to columns (an undeclared
     *                                          `toModelAttributes()` is still honoured while the duck type is migrated
     *                                          out); `false` ⇒ accept NOTHING, enforced by
     *                                          {@see \Splicewire\Beam\Http\Particle\ParticleController::rejectInput()};
     *                                          null ⇒ UNDECLARED — snake-map the request body whole, which is
     *                                          the residue, not a design. `null` is scheduled to become a
     *                                          synonym for `false`, and the gate on that flip is a
     *                                          MEASUREMENT rather than a memory:
     *                                          {@see UndeclaredInputAudit}'s
     *                                          `particle.resource-input` check (api-surface-coherence 117)
     *                                          counts the residue over REACHABLE write mounts, derived from
     *                                          the router on every run
     * @param  list<string>  $includes  default includes — compiled to BOTH the eager-load and the
     *                                  serialization axis by the hydrator (one list, no double-declaration)
     * @param  int  $perPage  default page size
     * @param  (Closure(mixed $model, mixed $input, mixed $actor): void)|null  $prepare  before-write hook
     * @param  (Closure(mixed $model, mixed $input): void)|null  $afterWrite  after-write relation-sync hook
     * @param  (Closure(Model): Data)|null  $project  a
     *                                                custom row→Data projector for a Data class with a named constructor (e.g.
     *                                                `ScaffoldPackData::fromScaffoldPack`); takes precedence over {@see $data}
     * @param  (Closure(Builder, ?string $realm): Builder)|null  $scope
     *                                                                   a row-level authorization scope applied to the SUBJECT-RESOLUTION base query the generic handler
     *                                                                   uses for `show`/`update`/`destroy` `findOrFail($id)` (ADR-0156 §83 mutation-scope widening). Absent
     *                                                                   the request-filter surface, this closure is the ONLY guard that keeps a Frame edit/revoke from
     *                                                                   reaching a row the caller may not touch — required for a resource whose model table is shared across
     *                                                                   callers/tenants (e.g. the central Sanctum token table: scope to the acting user's own tokens so a
     *                                                                   revoke-by-id can never delete another user's token). null (default) ⇒ the unscoped `model::query()`,
     *                                                                   and the same scope also narrows every list query. The optional second `$realm` param
     *                                                                   carries the resolved editor realm (e.g. `'admin'` vs `'tenant'`) so a shared resource can vary its
     *                                                                   row-level scope by realm (e.g. "My Teams" vs "Members" reading the same table under different
     *                                                                   realms); a closure that only declares one param is still called correctly — PHP ignores the
     *                                                                   uncalled extra arg.
     * @param  (Closure(Builder, ?string $realm): Builder)|null  $operationScope
     *                                                                            the population boundary used to resolve operation subjects when list admission is stricter than the operation's own authority. null (default) reuses the full `$scope` and therefore fails closed. Declare this only to split actor-relative list admission from tenant, owner, visibility or resource-identity predicates; those boundary predicates must remain here.
     *
     * The remaining params are the optional editor/**manifest** concerns — a resource that declares a
     * non-empty {@see $label} is {@see isPresented() presented} and projects into Frame via
     * {@see toResourceDefinition()}. A REST-only resource leaves them at their defaults.
     * @param  string  $label  nav label; a non-empty label marks the resource {@see isPresented() presented} (navigable)
     * @param  FormMode  $form  per-resource default form mode
     * @param  class-string|null  $editData  rare escape-hatch edit DTO (input-shape divergence)
     * @param  string|null  $policy  ability/policy key the injected can() resolves against
     * @param  class-string|null  $query  data-filters query class the ListShell facets bar rides (manifest)
     * @param  string|null  $group  the API-taxonomy group this resource belongs to — a key into the host's
     *                              `GroupRegistry` tree, or (for a package default the host has not adopted)
     *                              a loosely-spelled name or `navLabel` that `GroupRegistry::resolve()`
     *                              matches. ⚠️ **Despite projecting into `NavMetadata::$group`, this is NOT
     *                              the nav heading and never was** — see `$section`.
     * @param  string|null  $icon  nav icon key
     * @param  string|null  $section  host sitemap section this resource auto-attaches into; null = not in primary nav.
     *                                ⚠️ **NOT deprecated, and NOT derivable from `$group`** (api-surface-coherence
     *                                ticket 45). It is tempting to collapse `$section` into the group tree and
     *                                derive the nav heading from the group's ROOT ancestor, on the premise that
     *                                nav grouping and doc grouping are one taxonomy cut a level apart (ticket
     *                                01). Measured against the flagship host, they are two
     *                                taxonomies: nav's sections are `studio · calendar · knowledge · compliance ·
     *                                circuits · threads · system` (tenant) + `platform · market` (operator) —
     *                                **nine**, carrying entitlement gates, icons and hrefs — against the group
     *                                tree's **eight** roots `knowledge · composition · automation · governance ·
     *                                access · commerce · platform · lineage`. They **overlap on two**
     *                                (`knowledge`, `platform`). Deriving nav from `GroupRegistry::root()` would
     *                                move Circuits, Threads, Compliance and Studio into root headings the SPA
     *                                has no section for. `$group` was independently measured to have zero
     *                                production readers on the nav path — the join is `NavMetadata::$section`,
     *                                read by the host's `FrameResourcesInvocable` and nothing else.
     * @param  int|null  $navOrder  placement within the section
     * @param  string|null  $routeName  stable route identity a host binds the generated leaf under
     * @param  ResourceLayout|null  $layout  inner-layout grammar emitted on the ContextManifest
     * @param  bool  $readOnly  a machine-authored / view-only resource — no create/edit/delete through Frame (ADR-0156 §83). Projects `creatable: !$readOnly`; the generic {@see ParticleFrameResourceHandler} refuses store/update/destroy with a 405 when `! creatable`. Default false — writable.
     * @param  bool|null  $deletable  whether Frame destroy is allowed, INDEPENDENT of $readOnly (ADR-0156 §83 delete-independent widening) — for a prune-but-not-create/edit list. null (default) follows the create gate (`!$readOnly`); an explicit true opens destroy on an otherwise not-creatable resource.
     * @param  bool|null  $editable  whether Frame update (in-place edit) is allowed, INDEPENDENT of $readOnly (ADR-0156 §83 edit-independent widening) — for a create-and-delete-but-not-edit resource (e.g. invitations). null (default) follows the create gate (`!$readOnly`); an explicit false closes in-place edit on an otherwise creatable resource.
     * @param  bool  $showable  whether Frame serves a per-record detail (`records/{id}`, show), INDEPENDENT of $readOnly and $editable (F04 show-independent widening) — so a `readOnly` INSPECT resource (e.g. `operator-customers`) still exposes a detail view even though it 405s store/update/destroy. Defaults true (readable ⇒ showable); set false to make a resource genuinely list-only (no detail route).
     * @param  string  $singularLabel  display SINGULAR for docs/titles, for the mass/irregular nouns the inflector mangles (`media` singularizes to "Medium"; declaring `singularLabel: 'Media'` titles the download op "Media Download"). Empty (default) ⇒ inflect from the label/key as before. Display-only: carries NO framing/nav semantics ({@see isPresented()} still reads {@see $label} alone).
     * @param  string|null  $routeKey  the column the `{id}` path segment resolves against for
     *                                 `show`/`update`/`destroy` — a **declared route key**, the resource
     *                                 saying how it is NAMED (never where it is hung; that is the mount's
     *                                 concern). null (default) ⇒ `findOrFail($id)` against the primary key,
     *                                 today's exact path for every existing resource. A non-null column (e.g.
     *                                 `'slug'`) switches subject resolution to `where($routeKey, $id)->firstOrFail()`
     *                                 — and the PK stops resolving entirely, which is the point: one public
     *                                 identifier per resource, never two. Everything upstream is unchanged, so
     *                                 the lookup still runs THROUGH the relative base query and the {@see $scope}
     *                                 gate — which is what lets a route key be unique only **per parent** (a
     *                                 product slug unique per seller under `/sellers/{seller}/extensions/{slug}`)
     *                                 rather than globally.
     * @param  class-string<FrameResourceHandler>|null  $handler
     *                                                            the Frame CRUD handler that serves this resource. null (the default, and
     *                                                            the overwhelmingly common case) ⇒ {@see ParticleFrameResourceHandler}, the
     *                                                            ONE generic handler that runs the canonical CRUD off this declaration. A
     *                                                            non-null class-string is a resource saying its persistence is genuinely
     *                                                            bespoke — see `conduits`, whose federated edit writes an ALTERNATE SUBJECT
     *                                                            that the generic write pipeline `findOrFail`s before any hook can redirect
     *                                                            it.
     *
     *                                 **Why this is a declaration slot and not a host-side map.** It replaces
     *                                 `App\Frame\FrameResourceRegistry` at the flagship — a constructor-seeded
     *                                 `key => handler` table that had accumulated 19 explicit rows. That class
     *                                 was the residue of an earlier handler fold (ADR-0156; tower-api-dissolution #06-#18), which
     *                                 collapsed 18 bespoke per-resource handlers onto the one generic handler and
     *                                 left the table behind to say so. Its own docblock had already conceded the
     *                                 rest of its job away: `keysForRealm()` was delegated to
     *                                 {@see ParticleResourceRegistry}, "the declared membership authority", and
     *                                 the inverse `realmFor()` was deleted for having zero callers, on the
     *                                 reasoning that resurrecting an unused inverse is how a second authority
     *                                 gets recreated. The handler map was the last thing keeping it alive, and it
     *                                 was the same mistake one slot over: a second place, beside the declaration,
     *                                 where a fact about a resource was written down.
     *
     *                                 Two things go wrong when that fact lives in a host table. It **cannot
     *                                 express absence** — a lookup with a `?? DefaultHandler` tail answers for
     *                                 keys it has never heard of, so nine of the flagship's resources sat on the
     *                                 host's legacy handler for months with nothing able to report it, one of
     *                                 them (`users`) throwing on every non-empty read. And it **cannot be written
     *                                 by the party that knows** — every one of those resources is declared in a
     *                                 package, so the only place able to name a handler for `conduits` was a host
     *                                 file, which is why tower's `ConduitResourceData` docblock had to point at
     *                                 `\App\Frame\Handlers\ConduitResourceHandler` in prose. Declared here, the
     *                                 handler travels with the resource and a host that installs the package gets
     *                                 the right one without wiring.
     * @param  ResourceCreateAffordance  $createAffordance  WHERE this resource's create affordance lives — a PRESENTATION
     *                                                      slot, projected verbatim onto frame's
     *                                                      {@see ResourceDefinition::$createAffordance}. `'frame'` (the
     *                                                      default, and today's behaviour for every existing declaration)
     *                                                      means frame's own list Toolbar emits the "New …" button;
     *                                                      `'host'` means the host's page chrome owns the affordance — a
     *                                                      title-row button, a chooser dialog, a bespoke create sheet — so
     *                                                      frame emits none and the host stops spelling that by hand as
     *                                                      `Toolbar: () => null`.
     *
     *                                 ⚠️ **Independent of {@see $readOnly}, and the independence is the whole
     *                                 point.** `creatable` answers *may this be created at all*; this answers
     *                                 *whose job is it to draw the button*. A resource can be perfectly
     *                                 creatable with its affordance somewhere frame cannot see (all four
     *                                 opted-in surfaces), and a `readOnly` resource can still have a real,
     *                                 working create that is not a Frame write — `tenants` is exactly that
     *                                 (`readOnly: true` alongside `editData: CreateTenantData`, whose create
     *                                 submits to the REST provisioning endpoint). ANDing the two axes would
     *                                 delete a live button behind a green suite. Frame collapses them into ONE
     *                                 resolved value server-side in `ResourceDefinition::resolvedCreateAffordance()`,
     *                                 where `creatable` WINS: this slot can move an affordance, never re-open a
     *                                 closed write path.
     * @param  class-string<ResourceSummaryProvider>|null  $summaryProvider  the frame summary capability this
     *                                                                       resource answers at
     *                                                                       `resources/{key}/summary` — figures
     *                                                                       for a dashboard tile. Null (the
     *                                                                       default) projects
     *                                                                       {@see BeamResourceSummaryProvider},
     *                                                                       which counts through the SAME scoped
     *                                                                       builder the index reads and declines
     *                                                                       for a backing that cannot count.
     *                                                                       Mirrors `$filterProvider` slot for
     *                                                                       slot: hidden from the wire, preserved
     *                                                                       by overrides.
     */
    public function __construct(
        public string $key,
        public ResourceBacking|string $backing,
        public ?string $data = null,
        public string|false|null $input = null,
        public array $includes = [],
        public int $perPage = 20,
        public ?Closure $prepare = null,
        public ?Closure $afterWrite = null,
        public ?Closure $project = null,
        public ?Closure $scope = null,
        public ?Closure $operationScope = null,
        public string $label = '',
        public FormMode $form = FormMode::Enriched,
        public ?string $editData = null,
        public ?string $policy = null,
        /** @var class-string<ResourceReadPolicy>|null */
        public ?string $readPolicy = null,
        public ?string $readBoundary = null,
        /**
         * @var class-string|null ADR-0230 Public Read — the Data class a guest (null actor) receives. Non-null
         *                        admits a guest (narrowed to these fields and to {@see $publicScope}'s rows); null refuses every
         *                        guest on every read path, whatever the route middleware, `readPolicy` or model policy would
         *                        answer. See {@see declaresPublicRead()}.
         */
        public ?string $publicRead = null,
        /**
         * ADR-0230 — a guest's row narrowing, applied ON TOP of {@see $scope}, resolved from the annotated
         * class's `public static publicScope()` convention. Null means a guest reads the resource's own
         * `scope` unchanged. Only consulted when {@see $publicRead} is declared.
         */
        public ?Closure $publicScope = null,
        public ?string $query = null,
        public ?string $group = null,
        public ?string $icon = null,
        public ?string $section = null,
        public ?int $navOrder = null,
        public ?string $routeName = null,
        public ?ResourceLayout $layout = null,
        public bool $readOnly = false,
        public ?bool $deletable = null,
        public ?bool $editable = null,
        public bool $showable = true,
        public string $singularLabel = '',
        public ?string $routeKey = null,
        public ?string $handler = null,
        public ResourceCreateAffordance $createAffordance = ResourceCreateAffordance::Frame,
        /** @var class-string<ResourceFilterProvider>|null */
        public ?string $filterProvider = null,
        /** @var class-string<ResourceSummaryProvider>|null */
        public ?string $summaryProvider = null,
        /** Explicit schema identity; null uses the read Data class as the binding. */
        public ?string $schemaRef = null,
        /** @var class-string|null Frame handler create result; null uses the read Data class. */
        public ?string $createResultData = null,
        /**
         * graph-operations 04 (D2): where a MODEL-backed resource's edges are — `new ParentEdge('parent_id')` or
         * `new EdgeTable(…)`. Set, {@see backing()} supplies the {@see GraphsRecords} port over the resource's own
         * list ({@see EloquentGraphBacking}) and the four graph read operations derive at registration. Null (the
         * default) declares no graph. Refused at registration on a backing that is not one plain model
         * ({@see assertGraphSlot()}).
         */
        public ?GraphEdges $graph = null,
        /**
         * agreements 05 (ADR-0247 amendment): the Requirements this resource's verbs carry, e.g.
         * `[new Requires('terms', on: 'write')]`. Null (the default) declares none, and no audit counts the omission.
         *
         * A resource is two behaviors: {@see readBehavior()} `{key}:read` (list + detail) and {@see writeBehavior()}
         * `{key}:write` (create, update, delete). A Requires' `on:` picks one or `both`. The colon cannot collide
         * with an operation's `{resource}.{name}`. `on: 'create'` (agreements 16) is declared under `{key}:write` too,
         * and binds only a create: admission skips it for an existing record ({@see Requires::appliesToSubject()}).
         * One write schema serves create and update, so on an editable resource the member also renders on edit,
         * where it is not required.
         *
         * Admission runs AFTER the verb's own ability, so a caller who lacks it gets 403 and never learns the
         * Requirements: list after its read guards, detail and delete after their policy check, and create/update in
         * the write pipeline's {@see \Splicewire\Beam\Write\Stages\RequirementAdmissionStage}, right after
         * {@see \Splicewire\Beam\Write\Stages\AuthorizeStage}. An outstanding Requirement answers 428 with
         * {@see \Splicewire\Beam\Agreements\Data\RequirementRefusalData}.
         *
         * ⚠️ **A read Requirement refuses a guest even where {@see $publicRead} is declared.** A guest has no party
         * to have assented, so every outstanding Requirement stays outstanding: a Public Read admits a guest past
         * the ability, not past a Requirement. Declare the Requirement `on: 'write'` to keep guest reads open.
         *
         * @var list<Requires>|null
         */
        public ?array $requires = null,
        /**
         * ai-maturity-angle 09 (ticket 01 Ruling 2): what the generic record tools offer agents here.
         * {@see AgentAccess::Read} offers the records to read; {@see AgentAccess::Write} also to create and update
         * (never delete). `false` is declared not offered; `null` is undeclared, the residue
         * {@see \Splicewire\Beam\Doctor\UndeclaredAgentOfferAudit} counts. A declaration, never a grant: each call is
         * authorized as its actor through this resource's read guard or write gate.
         *
         * `Write` on a `readOnly` resource is refused here, because the resource itself refuses every write.
         */
        public AgentAccess|false|null $agent = null,
    ) {
        if ($agent === AgentAccess::Write && $readOnly) {
            throw new InvalidArgumentException("Particle resource [{$key}] declares `agent: AgentAccess::Write` but is `readOnly`; declare `AgentAccess::Read`.");
        }
        Requires::assertList($requires, "Particle resource [{$key}]");

        foreach ($requires ?? [] as $requirement) {
            if ($requirement->scope === 'occurrence' && $requirement->bindsRead()) {
                throw new InvalidArgumentException("Particle resource [{$key}] cannot declare an occurrence Requirement on reads; reads have no AgreementMemberData input.");
            }
        }

        $createsSubjectRequirement = false;
        foreach ($requires ?? [] as $requirement) {
            $createsSubjectRequirement = $createsSubjectRequirement
                || ($requirement->scope === 'subject' && $requirement->bindsWrite());
        }
        Requires::assertMemberInput($requires, $input, "Particle resource [{$key}]", $createsSubjectRequirement);
    }

    /** agreements 05: the behavior key a list or detail read is admitted under. */
    public function readBehavior(): string
    {
        return self::behaviorFor($this->key, 'read');
    }

    /** agreements 05: the behavior key a create, update or delete is admitted under. */
    public function writeBehavior(): string
    {
        return self::behaviorFor($this->key, 'write');
    }

    /**
     * `{key}:read` / `{key}:write`, for a caller that holds only the key (a frame definition).
     *
     * @param  'read'|'write'  $side
     */
    public static function behaviorFor(string $key, string $side): string
    {
        return "{$key}:{$side}";
    }

    /**
     * ADR-0230 — does this resource declare a Public Read? A declaration admits a guest (a null actor) to a
     * read narrowed to {@see $publicRead}'s fields and {@see $publicScope}'s rows; its absence refuses every
     * guest on every read path. Read from the declaration, never by running a query.
     */
    public function declaresPublicRead(): bool
    {
        return $this->publicRead !== null;
    }

    /**
     * Resolve this declaration's {@see $backing} to a live {@see ResourceBacking}.
     *
     * Resolution is per-call and happens at REQUEST time, never at boot, so a backing may take
     * constructor injection (the tenant connection, its sub-source repos).
     */
    public function backing(?Request $request = null): ResourceBacking
    {
        $backing = (new BackingResolver)->resolve($this->backing);

        // graph-operations 04: a declared `graph:` slot turns the plain model backing into the graph port over
        // the same model. assertGraphSlot() refused every other backing at registration.
        if ($this->graph !== null && $backing::class === EloquentBacking::class) {
            $backing = new EloquentGraphBacking($backing->modelClass(), $this->graph);
        }

        return $backing instanceof BindsResource
            ? $backing->forResource($this, $request ?? app(Request::class))
            : $backing;
    }

    /**
     * Whether this resource graphs its records: its backing implements {@see GraphsRecords}, or it declares a
     * `graph:` slot (graph-operations 04). Decided statically, so registration never resolves the backing.
     */
    public function graphsRecords(): bool
    {
        return $this->graph !== null || (new BackingResolver)->hasCapability($this->backing, GraphsRecords::class);
    }

    /**
     * A `graph:` slot is for a resource backed by ONE plain Eloquent model (the class-string form, or an
     * {@see EloquentBacking} instance). Any other backing implements {@see GraphsRecords} itself (ticket 01), so
     * a slot beside it is refused here, at registration, rather than silently ignored.
     */
    public function assertGraphSlot(): void
    {
        if ($this->graph === null) {
            return;
        }

        $plainModel = is_string($this->backing)
            ? ! is_a($this->backing, ResourceBacking::class, true)
            : $this->backing::class === EloquentBacking::class;

        if (! $plainModel) {
            $name = is_string($this->backing) ? $this->backing : $this->backing::class;
            $why = (new BackingResolver)->hasCapability($this->backing, GraphsRecords::class)
                ? 'it already implements '.GraphsRecords::class.', so the slot would be a second graph'
                : 'a backing class declares its graph by implementing '.GraphsRecords::class;

            throw new InvalidArgumentException("Resource [{$this->key}] declares graph: on backing [{$name}], which is not one Eloquent model: {$why}.");
        }
    }

    /**
     * The Eloquent model this resource is backed by, or null when its backing declares no single model.
     *
     * The successor to the old `$model` field for the readers that genuinely need a model class —
     * subject resolution, the doc-generation route-key probe, {@see ModelResourceIndex}. It is
     * **nullable**, which the field was not: `ParticleResource::$model` was a required, non-nullable
     * `string`, and that was the blocker preventing the two declaration types from merging, since
     * `members` and `review-queue` ship no model at all (ticket 11 §A10).
     *
     * ⚠️ A caller that only wants to QUERY should ask {@see backing()} instead. Reaching for the model
     * class to build `Model::query()` by hand re-creates the assumption that every resource is one
     * plain model — the assumption this slot exists to remove.
     *
     * @return class-string|null
     */
    public function modelClass(): ?string
    {
        return (new BackingResolver)->modelFor($this->backing);
    }

    /**
     * Is this resource **presented** — does a presentation surface (navigation, a dashboard, a console) show
     * it? The same predicate, by the same name, as Frame's {@see ResourceDefinition::isPresented()}
     * (herd-frame-convergence 17 Q2).
     *
     * A resource is presented iff it declares a non-empty {@see $label}: a presented resource has a name to
     * show. There is no override. Presentation governs display only; whether Frame serves the resource
     * follows readability ({@see ParticleResourceRegistry::hasAddressableResource()}), and who may reach it is
     * the access gate's question.
     */
    public function isPresented(): bool
    {
        return $this->label !== '';
    }

    /**
     * Project into Frame's agnostic manifest contract. Beam reflects this declaration and *feeds* Frame's
     * manifest machinery (Frame renders what it is handed). Creatable unless declared {@see $readOnly}
     * (ADR-0156 §83).
     *
     * `sourceKind`/`source` are no longer passed because frame no longer HAS them (ticket 13 steps 5+7):
     * they were beam's contract living in frame's class, with zero branching readers, and the backing
     * they discriminated is now a type rather than a pair of strings.
     *
     * `model:` IS still passed, and deliberately: it is a **server-side input** to frame, not a wire
     * field. Frame's own `ResourceAuthorizer` resolves the write-gate policy subject from it, and frame
     * hides it from both `GET /frame/manifest` and the generated TS type (schemastud/laravel-frame
     * ADR-0002). `query:` and `policy:` are server-side inputs on the same terms (ADR-0004): the filter
     * capability and the read/write gates read them off the object; the wire carries neither. `data:`,
     * `editData:` and `createResultData:` likewise stay class-strings here; frame projects each onto the
     * wire as the generated type's dot-form name. So the manifest never exposes a model to the browser —
     * resources are backed, not modelled (ADR-0212) — while the declaration's `modelClass()` still
     * reaches the one reader that needs it. `ParticleResourceRegistryTest` pins both halves.
     *
     * @param  string|null  $realm  The Frame realm requesting this projection; used to select the matching
     *                              mounted operation URLs while preserving neutral legacy routes.
     */
    public function toResourceDefinition(?string $realm = null): ResourceDefinition
    {
        if ($this->isPresented() && $this->data === null) {
            throw new RuntimeException(
                "ParticleResource [{$this->key}] is presented but has no read Data class; a presented resource must declare one (the SchemaDataResolver fallback was removed by ADR-0156)."
            );
        }

        return new ResourceDefinition(
            key: $this->key,
            filterProvider: $this->filterProvider ?? BeamResourceFilterProvider::class,
            summaryProvider: $this->summaryProvider ?? BeamResourceSummaryProvider::class,
            model: $this->modelClass(),
            data: $this->data,
            creatable: ! $this->readOnly,
            deletable: $this->deletable ?? ! $this->readOnly,
            editable: $this->editable ?? ! $this->readOnly,
            showable: $this->showable,
            query: $this->query,
            editData: $this->editData,
            createResultData: $this->createResultData,
            policy: $this->policy,
            form: $this->form,
            nav: new NavMetadata(
                label: $this->label,
                group: $this->group,
                icon: $this->icon,
                section: $this->section,
                navOrder: $this->navOrder,
                routeName: $this->routeName,
            ),
            layout: $this->layout,
            createAffordance: $this->createAffordance,
            // The declared display singular travels with the definition now. It has existed on this
            // class since the Scribe title strategies needed it (`media` → "Medium" is the whole
            // reason) and reached only the docs generator; frame's list toolbar was rendering the
            // raw KEY — "New scaffold-packs" — for a word the declaration already carried.
            singularLabel: $this->singularLabel,
            // The resource's opted-in operations, as frame ACTIONS (particle-operation-surface 21,
            // ADR-0223): an op declaring `affordance:` whose subject frame can place and which this host
            // mounted. Read off the operation registry and the router rather than declared here, because the
            // op is the declaration — a second list on the resource would be a second place to say it.
            actions: $this->frameActions($realm),
            // frame-foundation 83: the agreement keys this resource's read and write behaviours require (agreements 05),
            // from the requirements port, keys only; Optional (no `requires` key on the wire) when there are none.
            requires: ResourceDefinition::requiresFor($this->frameRequires()),
        );
    }

    /**
     * The agreement keys per behaviour for frame's manifest (frame-foundation 83): `{key}:read` and `{key}:write`, each
     * the distinct agreement keys the requirements port answers for it.
     *
     * @return array<string, list<string>>
     */
    private function frameRequires(): array
    {
        $declarations = app(RequirementDeclarations::class);
        $map = [];

        foreach ([$this->readBehavior(), $this->writeBehavior()] as $behavior) {
            $map[$behavior] = array_values(array_unique(array_filter(array_map(fn (Requires $requires): ?string => $requires->agreement, $declarations->requirementsFor($behavior)))));
        }

        return $map;
    }

    /** @return list<ResourceActionDefinition> */
    protected function frameActions(?string $realm): array
    {
        if (! function_exists('app') || ! app()->bound(ParticleOperationRegistry::class)) {
            return [];
        }

        return app(ParticleResourceActions::class)->for($this->key, $realm);
    }
}
