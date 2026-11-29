<?php

namespace Splicewire\Beam\Particle\Attributes;

use Attribute;
use Schemastud\Frame\Contracts\FrameResourceHandler;
use Schemastud\Frame\Contracts\ResourceFilterProvider;
use Schemastud\Frame\Contracts\ResourceSummaryProvider;
use Schemastud\Frame\Registry\FormMode;
use Schemastud\Frame\Registry\ResourceCreateAffordance;
use Schemastud\Frame\Registry\ResourceLayout;
use Splicewire\Beam\Agreements\Requires;
use Splicewire\Beam\Authorization\ResourceReadPolicy;
use Splicewire\Beam\Graph\Edges\GraphEdges;
use Splicewire\Beam\Http\Particle\ParticleController;
use Splicewire\Beam\Particle\AgentAccess;
use Splicewire\Beam\Particle\ParticleFrameResourceHandler;
use Splicewire\Beam\Particle\ParticleOperation;
use Splicewire\Beam\Particle\ParticleResourceRegistry;

/**
 * Marks a Data class as a **REST particle resource** — the attribute twin of the imperative
 * `$registry->register(new ParticleResource(...))` call (ADR-0116). Placed on the resource's read/index
 * projection Data class; boot-time discovery reflects it into a runtime
 * {@see \Splicewire\Beam\Particle\ParticleResource} and registers that into the
 * {@see ParticleResourceRegistry}, so the generic
 * {@see ParticleController} serves it — no per-resource controller AND no
 * per-resource provider registration.
 *
 * This is the REST/runtime sibling of frame's `#[ParticleResource]` (which feeds the admin *manifest*,
 * `ResourceDefinition`). The two are independent transports over the same `ParticleWriter`/hydrator: a
 * surface may carry BOTH (editable admin + REST) or just this one (headless REST).
 *
 * **The closure constraint (load-bearing).** A `ParticleResource`'s power is its closures — `scope`
 * (row-level auth), `project` (row→Data), `prepare` (pre-write), `afterWrite` (relation/media sync). PHP
 * attributes cannot carry closures. So this attribute carries only the SCALAR/class-string declaration;
 * the closures are resolved by CONVENTION from `public static` methods on the SAME annotated class, wired
 * in by {@see AttributedParticleDiscovery} when present (each is optional):
 *
 *   - `public static function scope(\Illuminate\Database\Eloquent\Builder $q): \Illuminate\Database\Eloquent\Builder`  (actor via the `Auth` facade — the beam scope convention)
 *   - `public static function publicScope(\Illuminate\Database\Eloquent\Builder $q): \Illuminate\Database\Eloquent\Builder`  (ADR-0230: a GUEST's rows are the resource's own `scope` narrowed by THIS; absent means a guest gets the resource's own `scope`. Only consulted when `publicRead:` is declared)
 *   - `public static function operationScope(\Illuminate\Database\Eloquent\Builder $q): \Illuminate\Database\Eloquent\Builder`  (operation population boundary; absent ⇒ full `scope`)
 *   - `public static function project(\Illuminate\Database\Eloquent\Model $model): \Spatie\LaravelData\Data`
 *   - `public static function prepare(\Illuminate\Database\Eloquent\Model $model, mixed $input, mixed $actor): void`
 *   - `public static function afterWrite(\Illuminate\Database\Eloquent\Model $model, mixed $input): void`
 *
 * The attribute is DECLARATION-only: it registers the resource into the registry. It does NOT mount routes
 * — routing (uri + middleware group) stays a host concern via `Route::particleResource($uri, $key, only:)`,
 * exactly as `#[ParticleResource]` registers a declaration while the host mounts the admin leaf.
 *
 * @api
 */
#[Attribute(Attribute::TARGET_CLASS)]
class ParticleResource
{
    /**
     * @param  string  $key  the registry key AND the data-filters resource key the list query rides
     * @param  class-string  $backing  WHAT backs this resource — a `ResourceBacking` class-string
     *                                 (container-resolved at request time) or an Eloquent model
     *                                 class-string, which is wrapped in an `EloquentBacking`. One
     *                                 polymorphic slot replacing the `model`/`source`/`sourceKind`
     *                                 triple (ticket 11); the ordinary case still names its model.
     * @param  class-string|null  $data  read/output Data class; null ⇒ the annotated class itself is the
     *                                   projection (the single-class default), unless a static `project()`
     *                                   convention method takes precedence
     * @param  class-string|false|null  $input  input Data DTO — declares `Splicewire\Beam\Write\Contracts\MapsToModelAttributes`
     *                                          for its write map (`toModelAttributes()` is still honoured undeclared,
     *                                          as a migration fallback). THREE-STATE, mirroring
     *                                          {@see ParticleOperation::$input} (api-surface-coherence 69):
     *                                          class-string ⇒ validated; `false` ⇒ accepts NOTHING, enforced with a 422;
     *                                          `null` ⇒ UNDECLARED, which still means snake-map-anything and is the residue
     * @param  list<string>  $includes  default includes (eager-load + serialization axis)
     * @param  int  $perPage  default page size
     *
     * The default sort is declared ON the read Data class via `#[Sortable(default: true)]` (one source of
     * truth for every list transport); there is no attribute-level knob.
     *
     * The remaining params are the optional editor/**manifest** concerns (RDU-02), mirroring the runtime
     * {@see \Splicewire\Beam\Particle\ParticleResource} one-for-one — so a resource can be fully described
     * declaratively ON its Data class (nav + edit surface + gates), not just its REST core. A resource that
     * declares a non-empty {@see $label} is FRAMED (it lights up the `@schemastud/frame` editor) and projects
     * into Frame's manifest; a REST-only surface leaves them at their defaults. The closure hooks stay
     * resolved from `public static` convention methods (attributes can't carry closures); these scalar
     * manifest fields are carried directly.
     * @param  string  $label  nav label; a non-empty label marks the resource framed (navigable)
     * @param  FormMode  $form  per-resource default form mode
     * @param  class-string|null  $editData  rare escape-hatch edit DTO (input-shape divergence)
     * @param  string|null  $policy  ability/policy key the injected can() resolves against
     * @param  class-string|null  $query  data-filters query class the ListShell facets bar rides (manifest)
     * @param  string|null  $group  nav group heading
     * @param  string|null  $icon  nav icon key
     * @param  string|null  $section  host sitemap section this resource auto-attaches into; null = not in primary nav
     * @param  int|null  $navOrder  placement within the section
     * @param  string|null  $routeName  stable route identity a host binds the generated leaf under
     * @param  ResourceLayout|null  $layout  inner-layout grammar emitted on the ContextManifest
     * @param  bool  $readOnly  a machine-authored / view-only resource — no create/edit/delete through Frame (ADR-0156 §83)
     * @param  bool|null  $deletable  Frame destroy gate, INDEPENDENT of $readOnly (ADR-0156 §83 delete-independent widening); null follows the create gate
     * @param  bool|null  $editable  Frame update gate, INDEPENDENT of $readOnly (ADR-0156 §83 edit-independent widening); null follows the create gate
     * @param  bool  $showable  Frame per-record detail gate, INDEPENDENT of $readOnly/$editable (F04 show-independent widening); defaults true
     * @param  bool|null  $frame  explicit override for the framed predicate: true forces framed even with an empty label, false forces REST-only even with a label; null ⇒ framed iff the label is non-empty
     * @param  string  $singularLabel  display SINGULAR for docs/titles when the inflector mangles the noun (`media` → "Medium"); empty ⇒ inflect from the label/key. Display-only — no framing/nav semantics
     * @param  string|null  $routeKey  the column `{id}` resolves against for show/update/destroy (e.g. `'slug'`); null ⇒ the primary key, today's path. A declared route key is the resource saying how it is NAMED — never where it is hung. Resolution still runs through the relative base query and the `scope` gate, so the column need only be unique per PARENT under a relative mount. See {@see \Splicewire\Beam\Particle\ParticleResource::$routeKey}
     * @param  class-string<FrameResourceHandler>|null  $handler  the Frame CRUD handler this resource is served by; null ⇒ {@see ParticleFrameResourceHandler}, the generic one. See {@see \Splicewire\Beam\Particle\ParticleResource::$handler} for why this is a declaration slot rather than a host-side lookup table
     * @param  ResourceCreateAffordance  $createAffordance  WHERE this resource's create affordance lives — carried onto {@see \Splicewire\Beam\Particle\ParticleResource::$createAffordance} and from there onto frame's `ResourceDefinition`
     * @param  class-string<ResourceSummaryProvider>|null  $summaryProvider  the frame summary provider this resource answers `resources/{key}/summary` through — carried verbatim onto {@see \Splicewire\Beam\Particle\ParticleResource::$summaryProvider}; null ⇒ beam's default, which counts through the same scoped builder the index reads. `splicewire:beam:make:particle-resource --summary` emits a provider class to name here
     */
    public function __construct(
        public string $key,
        public string $backing,
        public ?string $data = null,
        public string|false|null $input = null,
        public array $includes = [],
        public int $perPage = 20,
        public string $label = '',
        public FormMode $form = FormMode::Enriched,
        public ?string $editData = null,
        public ?string $policy = null,
        /** @var class-string<ResourceReadPolicy>|null */
        public ?string $readPolicy = null,
        public ?string $readBoundary = null,
        /**
         * @var class-string|null ADR-0230 Public Read — the Data class a GUEST (null actor) receives, i.e.
         *                        the fields a guest may read. A resource that declares a non-null `publicRead` admits a guest
         *                        (narrowed to these fields, and to the rows a `publicScope()` convention method allows on top
         *                        of `scope`); a resource that declares NONE refuses every guest on every read path, whatever
         *                        the route middleware, `readPolicy` or model policy would otherwise answer. May name the
         *                        resource's OWN read Data class when every field it projects is public (audiostud listen-songs).
         */
        public ?string $publicRead = null,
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
        public ?bool $frame = null,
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
         * graph-operations 04: where a model-backed resource's edges are, `graph: new ParentEdge('parent_id')` or
         * `graph: new EdgeTable(…)` (an attribute argument may be a `new` expression). Carried verbatim onto
         * {@see \Splicewire\Beam\Particle\ParticleResource::$graph}.
         */
        public ?GraphEdges $graph = null,
        /**
         * @var list<Requires>|null agreements 05: the Requirements this resource's verbs carry —
         *                          `requires: [new Requires('terms', on: 'write')]`. Carried verbatim onto
         *                          {@see \Splicewire\Beam\Particle\ParticleResource::$requires}, whose docblock carries the
         *                          rules (behavior keys, admission order, and that a read Requirement refuses a guest
         *                          even where `publicRead` is declared). Null declares none and is never counted.
         */
        public ?array $requires = null,
        /**
         * @deprecated Removed by aeee2b2 (2026-09-22): filtering derives from declarations. Accepted and
         * ignored for one release so an extension built before it (beam-extension-demo v1.0.0/v2.0.0)
         * does not fatal a host at `package:discover`. Remove once released extensions have moved on.
         */
        ?bool $filterable = null,
        /**
         * ai-maturity-angle 09: what the generic record tools offer agents on this resource. `AgentAccess::Read`
         * offers its records to read, `AgentAccess::Write` to read, create and update (no delete), `false` declares
         * it not offered, and `null` is undeclared and counted by `particle.resource-agent`. Carried verbatim onto
         * {@see \Splicewire\Beam\Particle\ParticleResource::$agent}. Last in the list, after the deprecated slot, so
         * no positional argument moves.
         */
        public AgentAccess|false|null $agent = null,
    ) {}
}
