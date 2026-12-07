# Particle doctrine — declare every boundary-crossing shape

> **Seam:** beam-tier contract reference · stack-blind · every mechanism it names is a beam dependency
> — `splicewire/laravel-beam`'s own attributes and the declarations supplied by its
> `schemastud/laravel-data-schemas` dependency. Scribe tooling is optional.

*Homed in `splicewire/laravel-beam`, next to the registries it governs. Moved here from the beam
runbook so a repo that vendors beam reaches it through beam's own `AGENTS.md` rather than a path on
one machine. One screen. Everything below is a link.*

## The invariant

> Every boundary-crossing data shape is a declared Data class, which feeds into and/or becomes a
> particle.

Three legal declaration sites — no fourth:

1. **`#[ParticleResource]`** — `backing:` (what the rows *are*), `data:` (the read projection) and
   `input:` (the write DTO).
2. **`#[ParticleOp]`** — `input:` and `output:`. On `kind: Stream`, `output:` is an **event-name map**
   (`['run_status' => [StatusData::class], …]`); on every other kind it is a single class-string.
   `ParticleOperation`'s constructor rejects the wrong pairing, so a mis-shaped declaration fails at
   registration rather than generating a wrong client type.
3. **`#[ResponseFromData]` / `#[RequestFromData]` / `#[StreamsFromData]`** on a controller method —
   for surfaces that are not particles. All three live in `schemastud/laravel-data-schemas/src/Http/Attributes`, retaining their
   `Rushing\LaravelDataSchemasScribe\Attributes` PHP namespace
   (`StreamsFromData` is repeatable and carries the wire event name). Precedence for a route's type is
   **macro → method attribute → particle-derived**; the host-side `->returns()` macro deprecates by
   attrition, not by a rename.

Don't hand-roll: `splicewire:beam:make:particle-resource` and `splicewire:beam:make:particle-op`
emit the attribute with every SHAPE slot filled (`input:`, `output:`, `ability:`, and on an op `affordance:` — a default-valued slot such as `method:` or `signed:` is deliberately omitted, because an omission and a decision must not be spelled the same), the classes those slots name, and the
`Particle::mount()` / `Particle::ops()` mount line to paste into the host's route file. `data:` is not a shape slot:
omitted, it defaults to the annotated class (`AttributedParticleDiscovery:164`), and a generator omits a self-naming
`data:` (tutorial-dx 06). A `--no-subject` op's mount line is printed with its placement: above the resource's `{id}`
routes (the ⚠️ below). For the third
site, `splicewire:beam:make:page {realm}/{name}` emits an Inertia page's `#[TypeScript]` props Data class, the
invokable action carrying `#[ResponseFromData]` (`--request=<Data>` adds `#[RequestFromData]`) that renders a Data
object, the typed `.tsx` page, and the route line.
The resource generator emits a label and an id list column; `--label=` deliberately keeps it addressable and not
presented. Its check reads frame's context block; column declarations are in `schemastud/laravel-frame`'s `docs/attributes.md`.

**A registered schema is not a fourth site.** A JSON Schema a tenant registers at runtime never declares a
resource. It may type one member of a Data class declared at one of the three sites: a Record's fields, or a
Hosted site's Page Fields. The request names the schema, every write validates the member against its latest
version, and every read serves the member beside the schema. One declared resource serves every registered
Collection's Records. Decision: ADR-0235.

## Where an operation renders

An op that declares `affordance: 'action'` (or `new ActionAffordance(label: …)`) is drawn by frame on its
resource's framed screen: beside the list's "New" when its subject has no coordinates, on each row and the
detail page when it addresses `{id}`. Its form is its `input:` (`input: false` is a confirm-only button), its
URL is its own mount, and its visibility is its own `ability:` on the plane the mount checks. `false` keeps it
API-only; omitted is undeclared and `particle.operation-affordance` counts it on a Write. A `ParentSubject` op
has no placement. Decision: ADR-0223 (and schemastud/laravel-frame ADR-0005 for the generic action).

## Where an operation mounts

The `Particle` facade owns mounting: `Particle::mount()`, `::ops()`, `::relative()`,
`::relatives()`. Filter metadata uses Frame `ResourceRoutes::filters()`; saved views use the declared
`saved-filters` resource. The former `Route::particle*` macros are deleted.

An operation mounts once at `{uri}[/{coordinate}…]/{op}`, named `{resourceKey}.{op}`.
Coordinates come from the declared subject's `pathParameters()` and default to `{id}`.
`names` supplies the enclosing mount's name stem; `name` overrides the full name.
The greenfield operation contract has no `{uri}/{id}/op/{op}` URL or
`{resourceKey}.op.{op}` name alias. Update callers directly; no alias option or telemetry
prerequisite remains. Historical dual-mount decisions are superseded by this contract.

`Doctor\ParticleSlotCollisionAudit` compares actual URI slots (including domain and method)
and route names. Literal `op` segments in resource prefixes remain part of those keys.

**A dot in an operation's name nests its address** (graph-operations 03). `graph.neighbours` mounts at
`{uri}/{id}/graph/neighbours`, named `{resourceKey}.graph.neighbours`; the registry key and the
permission name keep the dot too. Only the URL turns it into a slash. Nest with a dot, never a slash:
a name containing `/` is refused at the mount, because a slash would reach the generated clients'
method names. The key is `<resource>.<name>` and both halves may be dotted, so resource `a.b` with
operation `c` and resource `a` with operation `b.c` would share `a.b.c`. The registry refuses the
second registration and names both.

**A subject-free op is routed above the resource's own routes.** An op whose subject emits no
coordinate (`subject: NoSubject`, or a `ParentSubject` whose parameter the group already carries)
mounts at `{uri}/{op}`, the same slot shape as `{uri}/{id}`. Laravel matches first-registered.
Measured 2026-09-12 (`fragment-producers-and-chunking` 02): mounted after `show`, the op answered
`FragmentController@show` with `id = "search"`. `Particle::mount(…)->ops(…)` therefore mounts
subject-free ops first, then the CRUD verbs, then the ops that carry a subject. A nested name gets
the same protection: `{uri}/graph/cycles` is registered above a record op's `{uri}/{id}/cycles`.
`Tests\Particle\NestedOperationNameMountTest` pins the order. The ordering belongs to the fluent
mount. A hand-written `Particle::ops(…)` call still mounts where it is written, so put a subject-free
one above the resource's `{id}` routes yourself. `ParticleSlotCollisionAudit` does not see this slot.

## What BACKS a resource — one polymorphic slot, and a capability is allowed to be absent

⚠️ **`#[ParticleResource]` is NOT model-required, and has not been since particle-contribution-seam
ticket 11.** The attribute carries `public string $backing` and **no `$model` property at all** —
verified by reflection at `~/Herd/splicewire-app` on 2026-08-29, 26 properties, `model` not among them.
The `model` / `source` / `sourceKind` triple and its `model` XOR `source` contract are gone and were not
re-homed. Read `splicewire/laravel-beam` `src/Particle/Backing/` — every class there carries its own
reasoning.

The slot is polymorphic **on type**, never on a discriminator field (a `sourceKind` string with zero
branching readers is what the type test replaced). `BackingResolver::resolve()` takes three forms:

| given | meaning |
|---|---|
| a `ResourceBacking` **instance** | used as-is — imperative registration only, the attribute slot is a `string` |
| a `ResourceBacking` **class-string** | container-resolved **per request**, so it may take constructor injection |
| any other class-string | read as an Eloquent model, wrapped in `EloquentBacking` — the ordinary case |

So the ordinary declaration stays `backing: Silo::class`, one word longer than the `model:` it replaced,
and the declaration genuinely carries no model field. A model class-string is deliberately **not**
validated at declaration time (a host's model, or a fictional FQCN used to exercise the manifest without
a database, are both legal); a bogus one fails at the first query, exactly where `$model::query()`
already failed.

### The capabilities, and declining one is an ANSWER

`ResourceBacking` is a **marker with no methods**. Every real job is a capability sub-interface, and a
backing implements the ones it genuinely has:

- **`StreamsRecords`** — `records(filters, cursor, perPage): CursorPaginator`. The GENERAL list
  capability, the one a non-Eloquent backing can honestly implement.
- **`QueriesRecords`** — `query(filters): Builder`. Eloquent-only and **narrower, not weaker**: it hands
  back a query the caller may still compose, which is what data-filters, saved filters, owner scoping and
  the declared `#[Sortable(default: true)]` order need in order to work *on* the query. Implement both and
  the `BacksEloquent` trait expresses `records()` in terms of `query()` for free.
- **`ResolvesRecord`** — `resolve(id, filters): ?ResolvedRecord`, a projected detail read for a union-ish
  backing. The union-arm discriminator rides the same opaque `$filters` bag every other capability takes,
  so **a caller hands every capability the identical argument shape**.
- **`WritesRecords`** — `resolveForWrite()` + `newRecord()`. A write needs the mutable record, not a
  projection, which is why it does not reuse `ResolvesRecord`.
- **`BacksModel`** — `modelClass()`: every row is an instance of ONE Eloquent model. **Conditionally**
  required: a backing whose rows are pivot rows, or span two record types, has no legal answer and must
  not invent one. That is exactly why it is a capability and not a method on the port.
- **`DeclaresFilterVocabulary`** — `filterVocabulary(): FilterVocabulary`. The streams-only backing's way
  to have a FilterPanel: a list of `DeclaredFacet`s (name, operator, control, options source or inline
  domain, sortable flag) projected to the same `x-filter`/`x-sort` dialect data-filters reflects off a
  `#[Filterable]` Data class, so `@schemastud/facets` is one client over one schema. It declares the
  vocabulary only — `records()` still applies it — and it belongs to a backing WITHOUT `QueriesRecords`,
  or to a queryable one whose rows have no filter Data class (a registered Collection's, ADR-0235). Any other
  queryable backing's vocabulary is its filter Data class, and one carrying both is reported by
  `particle.capability-disagreement` as two vocabularies. Frame's filter provider serves this declaration
  and rejects a competing data-filters query under the same key. Saved-view validation uses the same
  declared vocabulary without executing the backing. A non-Frame particle list can compose its query
  and authorization without exposing Frame metadata or saved-view CRUD.
  `…/filters/options/{ref}` answers only the handles the declaration names. Model
  reading: `splicewire/tower` `src/Frame/Sources/ReviewQueueUnionSource.php`, whose tower test pins the
  declared names against `ReviewInbox::applyFacets()`.
- **`GraphsRecords`** — `graph(filters): GraphStore`, a `rushing/php-graphine` store over the records, already
  scoped to the actor by the same filter bag every capability takes. A record the actor cannot list is not a
  node, so no path runs through it. Having it is what derives the four graph read operations at registration
  (graph-operations 02): `graph`, `graph.cycles`, `graph.neighbours` and `graph.path`, mounted under
  `{uri}/graph`, `{uri}/graph/cycles`, `{uri}/{id}/graph/neighbours` and `{uri}/{id}/graph/path` only when the
  host writes `->ops()`. Their read gate FAILS CLOSED: each runs the resource's read gate through
  `ResourceReadGuard::inspectRead()`, not the list's `bindReadContext()` Public Read floor, so a guest who may list
  the resource through a declared Public Read is still refused 403 by all four. Depth and node count are capped by
  `beam.core.graph`; a request or a scoped set past a cap is refused with the declared `over_limit` body, never
  truncated. **A node is a reference, never a payload:** `{ id, type, resource, label }`, and an edge is
  `{ from, to, type, weight }`. A row's data is read through the resource's own projection, never carried on a
  node. A resource backed by one plain Eloquent model gets the port without writing a backing, through the
  `graph:` slot: `new ParentEdge('parent_id', label: 'name')` or `new EdgeTable(…)` (graph-operations 04).
  Its store is built from the resource's own list (`ParticleListQuery::forList()`), and the scoped set is
  counted before anything loads.

⚠️ **A declined capability is a legitimate answer, never an error, and the readers are written that way.**
`EloquentBacking` deliberately declines `ResolvesRecord` — a model-backed detail runs through the
declaration's own `data:`/`project:` projection, and adding it would give the model path a second
competing projection route. `ParticleResourceModelResolver` states the general rule: *absence is a return
value here, never an exception* — an unknown key, or one whose backing declares no single model, yields
`null` and lets the caller decide. `ModelResourceIndex` simply omits such a resource. Measured on the
flagship 2026-08-29: **44 registered resources, 2 of them with a null model** (`members`,
`review-queue`), and both read correctly rather than throwing.

### Model, stored-payload and collection backings

`EloquentBacking` wraps an explicitly selected model. A new writable resource defaults to
`ActorOwnedParticleBacking`, which stores declared business payload in BeamParticle and requires explicit
read/write authorization. It composes the existing schema binding and writer engines; see
[actor-owned storage](../actor-owned-particles.md). Schema-authored Collections use
`Splicewire\Beam\Collections\CollectionBacking` in `src/Collections/` (distinct from the in-memory collection
arm below) and their existing catalog. Multi-source lists use these backing capabilities:

- **`CompositeBacking`** — N arms read as one ordered, cursor-paged list. Implements `StreamsRecords`,
  `ResolvesRecord` and `DeclaresFilterVocabulary`; **declines `BacksModel` and `WritesRecords`** (a
  composite backs no single model, and a write across arms has no subject — so opening `creatable` on a
  composite resource is refused at registration, not 405'd at runtime).
- **`CollectionBacking`** — the smallest thing that can be an ARM: a materialized, ordered collection
  given a keyset cursor on `(sortKey, idKey)`. It is the honest shape for a read-model whose narrowing
  happens in PHP, and it says so rather than pretending a `LIMIT` would be correct.

Declaring a composite is three methods. Arms are **keyed by the `source` discriminator** — the same value
that rides `filter[source]` and the detail route's `?source=` — and an arm is anything `BackingResolver`
accepts (a `ResourceBacking` instance or class-string, or a model class-string, so an Eloquent arm costs
nothing):

```php
class MyQueue extends CompositeBacking
{
    public function __construct(protected Inbox $inbox)
    {
        parent::__construct(sortKey: 'createdAt');   // every arm pages by this, DESCENDING
    }

    protected function arms(): array                  // declaration order is the merge's tie-break
    {
        return ['circuit' => new CircuitArm($this->inbox), 'workflow' => new WorkflowArm($this->inbox)];
    }
}
```

What the composite then does for free: `filter[source]` **narrows the arm set before anything is read**;
`resolve($id, $filters)` dispatches to `$filters['source']`'s arm (absent ⇒ the first arm that answers
non-null, because the same row id can exist under two arms); `filterVocabulary()` declares `source` over
the arm keys and unions whatever the arms declare, deduplicated by facet name — facets are **not** prefixed
by arm, because a facet's name IS the wire key and `$filters` reaches every arm verbatim anyway.

The merge itself is a **socket**: `MergeStrategy`, plugged by handle through the `beam.particle.merge`
registry, mirroring the grounding kernel's fusion socket one tier over. Beam plugs `ordered` — a k-way
merge whose cursor is an encoded `{arm => armCursor|null}` map, so page N resumes each arm exactly where
page N−1 stopped. Ranked (relevance-fused) merging is a different plug under a different handle and beam
never learns its name. **Ordered mode's whole contract with an arm is one sentence: every arm pages
itself by the declared sort key, descending.** Model reading: `splicewire/tower`
`src/Frame/Sources/ReviewQueueUnionSource.php` and `src/Review/Arms/` (beam ADR-0220).

An arm does not have to be a collection. `splicewire/tower`'s `ActivityBacking` is two `EloquentBacking`
arms over the SAME table on two different CONNECTIONS — the central schema's `activity_log` and the
acting tenant's — merged on `created_at`, which is the union a `Builder` cannot express at all. It is also
the first composite mounted over REST (composite-backing 04). Two things it demonstrates that the review
queue does not: an arm that is a real query pages with a real `LIMIT` and needs no `CollectionBacking`; and
`id` is a legal tiebreak WITHIN an arm and an illegal one ACROSS arms whose id sequences are independent —
cross-arm ties break on **declaration order**, which is a fact rather than a coincidence.

### Capability is the CEILING; the affordance flags may only narrow

`instanceof WritesRecords` is what the backing **can** do; `creatable`/`editable`/`deletable`/`showable`
are what the resource **may** do. Filtering is derived from filter definitions or backing vocabulary. Opening a write affordance against a non-writing backing
is a declaration error the author could have gotten right, so `ParticleResourceRegistry::register()`
throws at registration — measured verbatim:

```
Resource [probe-bad] declares creatable/editable/deletable but its backing [Splicewire\Tower\Frame\Sources\MembershipSource]
cannot write (it does not implement …\WritesRecords). Capability is the ceiling: an affordance may narrow
what a backing can do, never widen it.
```

The reverse — a writing backing declared `readOnly` — is the mechanism working, not a finding. The
**read** axis is unvalidated at registration (`showable` defaults to true, so a custom backing
acquires the detail claim by saying nothing), which is why the live population is reported,
advisory, by `surgeon:audit`'s `particle.capability-disagreement`. The whole picture per host:

```
XDEBUG_MODE=off herd php artisan splicewire:beam:particle:resources --json     # add --disagreements to narrow
```

### When imperative `register()` is genuinely required — and when it is a fossil

The attribute and `ParticleResourceRegistry::register()` build the **same** runtime `ParticleResource`;
`AttributedParticleDiscovery::resourceFromAttribute()` passes `backing:` through verbatim. So the only
real reasons to register imperatively are:

- the backing is a pre-built **instance** rather than a class-string (the attribute slot is `string`);
- a slot needs a **non-constant expression** — but check first whether a `ResourceBacking` class-string
  answers it better, because that resolves at **request** time rather than boot. Three freeze points, and
  only the last follows a host's config: attribute ⇒ compile · imperative `new ParticleResource(...)` ⇒
  boot · a `ResourceBacking` class-string ⇒ request. `splicewire/laravel-beam-accounts`
  `src/Particle/Backing/ConfiguredUserBacking.php` is the worked example (the `users` resource, whose
  model is the host's);
- the Data class is one you cannot annotate.

**"The backing is not an Eloquent model" is NOT on that list**, and the closures are not either — `scope`,
`project`, `prepare` and `afterWrite` are resolved by convention from `public static` methods on the
annotated class.

⚠️ **`splicewire/tower`'s `src/Frame/TowerFrameResourceProvider.php` still says otherwise**, and its
docblock is the reason this section exists: it justifies registering `members` and `review-queue`
imperatively with *"the unified `#[ParticleResource]` attribute is model-required (`public string
$model`, no `$source`)"*. That sentence describes an attribute that no longer exists. Probed at the
flagship on 2026-08-29 — a throwaway class carrying
`#[ParticleResource(key: 'probe-members', backing: MembershipSource::class, data: MembershipResourceData::class, readOnly: true, …)]`
reflected, registered and read back clean, `modelClass()` null, `isPresented()` true. **Both registrations
are declarable by attribute today.** Tower was deliberately left unchanged; this is a recorded finding,
not a landed migration.

⚠️ **The transport constraint that used to sit here is GONE for lists** (composite-backing 04). This
paragraph read *"`ParticleController` (REST) demands `QueriesRecords` and refuses a merely-streaming
backing by name … a `StreamsRecords`-only resource is a Frame-transport resource"*. Since 04 both
transports serve a streams-only LIST: `ParticleController::index()` branches to `streamedIndex()` when the
backing streams and does not query, and answers through `ResponseEnvelope::streamed()` —
`{ data, limit, nextCursor }`, no `offset`/`total`, because a cursor page over N sources knows neither.
What still demands `QueriesRecords` is **subject resolution and the relative-mount base**: `show`,
`update`, `destroy` and `/{parent}/{children}` all go on composing a builder, so a streams-only backing is
list-only over REST and `queryableBacking()` still refuses it by name for the rest. A resource served that
way gets its filter panel from `DeclaresFilterVocabulary`. Model reading: `splicewire/tower`
`src/Particle/Backing/ActivityBacking.php` — a REST-mounted composite — and beam ADR-0221.

## Putting a resource on screen

Declare the resource with `#[ParticleResource]`, give it a `label`, and put frame's `#[Column]` on the
Data properties the list should show. The particle generator supplies a label and an id column.
Beam's `ParticleResourceRegistryAdapter` projects the declaration into frame's registry; a host does
not attach a second producer. A custom CRUD implementation goes in the resource's `handler:` slot.

Frame's [attribute reference](https://github.com/schemastud/laravel-frame/blob/main/docs/attributes.md)
covers all nine attributes, their contexts and wire output. The default form mode is `enriched`,
which keeps declared widgets;
choose `bare` deliberately when the form should use its plain controls.

Commit the host's `resources/frame/vocabulary.json`, generated from its kit's widget registry with
`pnpm frame:vocabulary --write`. Include each host chrome's reader module with repeatable
`--readers` flags; Beam's module is `@splicewire/beam-inertia/frame-readers`. A source module or
package subpath defaults to a `FrameReaders` map of `<group>:<key>` to the imported reader
function or component (`import type { FrameReaders } from '@schemastud/frame/vocabulary'`).
The generated `reads` list is the sorted union of Frame's readers and those modules. Missing files or a missing `reads` list are
inconclusive; a present empty `reads` list is compared and reports every missing client key.

Beam's doctor reports five advisory IDs: `FramedDeclarationAudit` owns `frame.vocabulary`,
`frame.widget-name`, `frame.widget-node-type` and `frame.projection`; `FrameWireKeysAudit` owns
`frame.wire-keys`. Both audit classes belong under `Splicewire\Beam\Doctor`.

## What a declaration buys — the generation chain

This is *why* you declare. One declaration feeds four consumers, so the UI is locked to the backend by
construction rather than by discipline. The runbook's `references/frontend.md` states the stack-blind
version of this contract (producer authors, consumer generates); below is the beam-tier concrete chain.

```
                       ┌─ typescript:transform  → DTO types        (generated.d.ts, or modules)
a declared Data class ─┼─ schemas:generate      → resources/schemas (JSON Schema, committed)
   (any of the 3 sites)├─ generate:client       → routes.ts, hooks/, aliases.ts (committed)
                       └─ scribe:generate       → openapi.yaml  ⚠ NOT in the umbrella, gitignored
```

`splicewire:beam:generate:assets` is the umbrella and runs the **first three** in dependency order
(pipeline is a config seam, `beam.client.assets.generators`). Regenerate, then a dirty tree is the
drift signal. `--json` emits a `{ran, skipped, failed}` summary, so a generator this host
legitimately lacks is a *reported* skip, not ambiguous silence.

The first leg's wiring, what reaches it and how to prove a change: `docs/agents/typescript-generation.md`.

**The gate is `returns`.** No resolved `returns` on a manifest entry ⇒ a line in `routes.ts` and
nothing else: no typed hook, no alias, no store. `streams` is a parallel gate emitting a discriminated
union per wire event plus a `useSseStream` hook. So a declaration is not documentation — it is the
difference between a typed hook and a bare path string.

**Type names are the class's real native namespace**, dots for backslashes
(`Splicewire.Tower.Data.AgentData`). There is no `App.Data` rebasing — that remap was removed because
it had to be hand-kept in sync; native FQNs are globally unique, so this is collision-proof.

**The Frame manifest row is the fifth consumer, and it speaks the same names.** `toResourceDefinition()`
feeds `GET /frame/manifest`, and on that wire a resource is `{key, data, affordances, nav, …}` where
`data` is the generated type's dot-form name (`Splicewire.Tower.Data.AgentData`) — the identifier the
client already holds from `typescript:transform` — and there is **no `model` key at all**. The
declaration still hands frame `modelClass()`, because frame's write gate resolves the policy subject
from it; frame keeps it server-side and hides it from the JSON and the TS type
(`schemastud/laravel-frame docs/adr/0002-…`). The rule this closes: the wire must not say "modelled"
where the declaration says "backed" (ADR-0212). Measured 2026-09-12: zero manifest-entry readers of
`.model` across every host UI, starter and JS package; the one PHP reader is frame's own
`ResourceAuthorizer`.

**The manifest row carries no PHP class-string at all** (`schemastud/laravel-frame docs/adr/0004-…`).
A class-bearing slot is one of two kinds. A Data-class slot (`data`, `editData`, `createResultData`)
ships its generated type's dot-form name. A server-side input (`model`, `query`, `policy`, the filter
and summary providers) is hidden from the JSON, the TS type and the response schema. `policy:` is
hidden whether it holds a Gate ability or a policy class; the client asks the injected `can()`.
Declare either kind freely. The projection happens in frame's `ResourceDefinition`, not in your
declaration.

**Two schema-driven UI rungs terminate in `@schemastud/seam`**, and neither wants per-resource UI code:
`@schemastud/frame` renders admin CRUD straight off a `#[ParticleResource]`'s manifest fields
(`label`, `form`, `layout`, … — the edit form's schema comes from `…/resources/{key}/schema`, which
reflects `editData ?? data` server-side); BeamUx renders a site's own front-end off a `BeamUxEntry`'s
schema. A `.tsx` component's props can be *inferred* into a draft JSON Schema — never with fabricated
widgets or `$ref`s, and graduating the draft is a separate authoring act.

**Which HANDLER runs a resource's CRUD is a declaration slot too — `handler:`.** Omit it and the
resource rides `ParticleFrameResourceHandler`, the one generic handler; name a class and that class
serves it. There is exactly one non-null instance in the estate (`conduits`, whose federated edit
writes an alternate subject the generic write pipeline `findOrFail`s before any hook can redirect it).

The slot exists because the alternative had been tried and failed twice over. The flagship carried
`App\Frame\FrameResourceRegistry`, a constructor-seeded `key => handler` table — the residue of the
ADR-0156 fold, which collapsed 18 bespoke handlers onto the generic one and left a table behind to say
so. It had already conceded most of its job (`keysForRealm()` delegated to `ParticleResourceRegistry`,
"the declared membership authority"; the inverse `realmFor()` deleted for having zero callers, on the
reasoning that *resurrecting an unused inverse is how a second authority gets recreated*). The handler
map was the same mistake one slot over: a second place, beside the declaration, where a fact about a
resource was written down.

Two failure modes follow from that placement, and both were live:

- **A host table cannot express absence.** `$this->handlers[$key] ?? DefaultResourceHandler::class`
  answers for keys it has never heard of, so a miss is indistinguishable from a choice. Nine of the
  flagship's framed resources were never listed and therefore sat on the host's *legacy* handler
  undetected — one of them, `users`, throwing `CannotCreateData` on every non-empty read, in a repeat
  of the `hooks` defect (api-surface-coherence 107) that outlived its own repair because that repair
  named one key instead of asking which others were absent. A read that cannot miss cannot report one.
  ⚠️ Note the direction: absence produced the **legacy** handler, so the explicit rows naming the
  generic one were **load-bearing**, not padding. Deleting them as no-ops would have moved 18
  resources *backwards*.
- **A host table cannot be written by the party that knows.** Every one of those resources is declared
  in a *package*, so the only place able to name a handler for `conduits` was a host file — which is
  why tower's `ConduitResourceData` docblock pointed at `\App\Frame\Handlers\ConduitResourceHandler`
  in prose. Declared on the resource, the handler travels with it and an installing host wires nothing.

`Splicewire\Beam\Frame\DefaultParticleResourceHandlerResolver` reads the slot. Its `handlerFor()`
**throws** `UnknownFrameResource` for a key this host does not declare, and `handlerIfDeclared()` is
the nullable half — the `get()`/`find()` pair `ParticleResourceRegistry` already ships, mirrored one
tier out. A caller wanting a default supplies it at its own call site. The throw is safe because
Frame's transport resolves a `ResourceDefinition` (and 404s) before it ever asks for a handler, and
because every Frame manifest key is a registered particle at every host — set difference empty across
the flagship and 11 `~/Herd` roots. Enumerate hosts from disk when re-checking that, never from
`symlinks.json`, which cannot see the three starter symlinks.

### How far the chain is wired (updated: particle-doctrine-followups 12–14)

The four gaps this section used to list are closed or explicitly decided; what remains open is stated
last.

- **The client runtime contract is owned and audited.** `@/lib/api` / `@/lib/routes` stay host-owned,
  but the contract is written down (`splicewire/laravel-beam` `docs/client-runtime-contract.md`), a
  reference implementation ships (`vendor:publish --tag=beam-client-runtime`; the beam starter carries
  it pre-published plus a committed generated tree), and `sdk.client-runtime-contract` (advisory)
  reports a host whose modules are missing or don't export the required symbols. The backwards type
  dependency is gone: **the generator owns `RouteMap`** and emits it in `routes.ts`; a host runtime
  may widen entries on top, never constrain the emission. The two live implementations still diverge
  (axios + operator tier + upsell interceptor vs minimal `fetch`) — that is recorded as legitimate
  per-host character, not normalized.
- **Streams reach OpenAPI.** `UseDataStream` (scribe bridge) reads `#[StreamsFromData]`, and the
  platform's `ParticleResponseStrategy` routes a Stream operation's `output:` map through the same
  shared stash. Structural limit, stated: OpenAPI 3.1 has no native per-event schema slot for
  `text/event-stream` (AsyncAPI's territory), so the event union rides the **`x-sse-events`** vendor
  extension on the content entry — in the document and diffable, just not in a native slot.
- **The disk schema tree is app-only *by design*** (recorded at the config key,
  `data-schemas.auto_discover_types`): it is the app's own published artifact set, while package DTOs
  reach the spec in memory and TS via the transformer — two differently-scoped projections of one
  generator, on purpose. The schema leg now has its first guard: `schema.projection-drift` (advisory)
  reports a *declared* Data class whose disk schema is missing ("declared but never emitted") or
  unequal to an in-memory regeneration ("stale relative to the declaration"); "nothing declared"
  stays the negative-space detector's territory.
- **The regenerate-and-diff gate covers all three hosts.** The platform's CI job now runs all three
  umbrella generators *including the client* and diffs all the artifact trees (`ui/src/generated`
  included); the converged satellite's `generate` scripts name commands that exist again and its CI
  gained the same gate; the third host's absence of a client leg is recorded as deliberate in its
  `config/beam.php` (it routes through Wayfinder). The `@splicewire/_resources` DTO projection's
  staleness is detectable via the platform's `npm run verify:resources` (local-only by construction —
  the projection lives outside the repo). See the runbook's `references/conformance.md` clean-build
  assertion for why a **clean** generation is the point.

Still honestly open: the OpenAPI spec itself stays gitignored and rebuilt per run, so there is no
OpenAPI *diff* gate; and the platform's CI baseline is known-broken upstream of the gates (stale
co-dev `composer.lock`, a vitest step that dies before `tsc` runs) — labeled in the workflow, owned
by the sessions whose in-flight work broke it.

`surgeon:audit` guards the TypeScript and client legs (six audits) **plus** the client runtime
(`sdk.client-runtime-contract`) and the schema leg (`schema.projection-drift`); only the OpenAPI
document itself remains gate-less.

## The four exceptions — narrow, and declared at the site

- RFC 8628 device-authorization grant (IETF-frozen wire format; the spec forbids evolving it).
- `Mcp::oauthRoutes()` — vendor-mounted; you cannot annotate routes you did not declare.
- Sanctum / stancl vendor internals — declaring auth into a registry that needs auth to boot is circular.
- The literal pre-boot installer path (`laravel-beam/src/Install/`) — only code that runs before
  registries exist.

Health endpoints and `/broadcasting/auth` are *outside* the doctrine's extension, not exceptions.

**So are description documents** (beam-facade ticket 114). A surface whose response body IS a
contract-description document in a schema/description media type — `beam/openapi.{yaml,json}`, and
the public schema door `GET <$id>` serving `application/schema+json` — is not a boundary-crossing
application data shape; it is the description *of* those shapes, and its vocabulary is defined by a
specification this estate does not own. Declaring one means modelling OpenAPI or JSON Schema itself
as a Data class, for a generated type that says nothing.

The test is the **media type**, not "it returns a document" — that phrasing is what a future surface
would abuse. `text/markdown` source bytes are application data and stay in the population; so does a
`204` with no body, which is undeclared for a different reason. Enforced in
`UndeclaredSurfaceAudit::DEFAULT_EXEMPT_URIS` / `DEFAULT_EXEMPT_NAMESPACES`, by exact URI or exact
controller FQCN, so the population of exemptions stays countable.

## Four one-line rules

- **List facets derive from the resource declaration.** Read Data properties carry
  `#[Filterable(operator: …)]`, `#[Sortable(default: true)]` and `#[Includable]`. Beam resolves those
  attributes to a ResourceQuery without a resource-level filtering flag or a separate opt-in.
  An explicit data-filters registration takes precedence and can supply a custom query; invalid
  declared wiring remains an error. No filter/sort/include declaration means an empty capability,
  not a missing resource. The frontend reads this through Frame resources.

  REST, Frame and summary reads use the shared list composer. It retains the backing's predicates,
  relative-parent restriction and resource scope, intersects canonical and selected variant query
  scopes, then applies declared filters, sorts and includes. Hydrators project records; they do not
  select a list-query strategy. Caller filter parameters never establish authorization.

  A backing that owns filtering declares `DeclaresFilterVocabulary`, including streams without an
  Eloquent builder. Its vocabulary supplies the same Frame filter panel. Do not register a throwing
  query to obtain that panel: competing backing vocabulary and registered query declarations are
  invalid. Empty resources require no backend opt-out or frontend suppression slot.
- **Derived vs. published.** A rendering stays derived unless it becomes independently addressable
  *and* independently editable — at which point it is not a rendering, it is a publish, and
  `PublishPayload` is the seam. Fidelity (and therefore whether a write verb exists at all) is read
  from **certification, never a self-declared claim** — for renderings and for lenses alike; an empty
  proof certifies `Lossy`.
- **⚠️ A write DTO field written `public ?T $x = null` cannot express "clear this".**
  `Spatie\LaravelData\DataPipes\DefaultValuesDataPipe` checks `hasDefaultValue` **before**
  `type->isOptional`, so a declared default always wins and an **absent** field arrives as `null` —
  never as `Optional`. Three input states (absent / present-and-null / value) collapse to two, and a
  `toModelAttributes()` gating on `!== null` then **cannot null out a column**: it can set and never
  clear, silently, with a 200. Verified at runtime, not reasoned about.

  The fix, per field: type becomes `T|Optional|null`, the **`= null` default is removed** (use
  `= new Optional` when parameter order needs a default — the sentinel IS the default), and the gate
  becomes `! $this->x instanceof Optional`. Absent ⇒ untouched · present-and-null ⇒ written as null ·
  value ⇒ written. Restoring the `= null` makes the `Optional` arm unreachable again, so say so in the
  docblock.

  **It is a per-field judgment, never a sweep.** Convert a field only when *clearing* it is a real
  caller intent AND the column is nullable — converting a `NOT NULL` column turns a silent no-op into
  a constraint violation, and converting an authorization-bearing field can widen reach past a check
  that only runs on create. Leave the rest on the `!== null` path and say in the docblock why. Never
  `get_object_vars` in a write map — it leaks `Optional` sentinels onto the write. Model reading:
  `splicewire/tower` `src/Data/Compliance/OpenApiSpecInputData.php` (mixed gates, one clearable field)
  and `splicewire/laravel-beam` `src/Data/HookInputData.php` (mixed gates, with the non-conversions
  argued).

  ⚠️ **And the conversion is not done until every READER of the field is three-state aware.** A `??`,
  `?:`, `!== null` or `(string)` on a now-`Optional` field silently collapses the third state — which,
  on a re-validation keyed to "did the caller change this?", is a *skipped authorization check*, and on
  a cast is a runtime TypeError. Grep every reader before converting.
- **The write map is a declared contract, not a duck type.** A class named in an `input:`/`editData:`
  slot declares `Splicewire\Beam\Write\Contracts\MapsToModelAttributes`; its docblock is where the
  three-state rule above is written down. Every transport maps through the one
  `Splicewire\Beam\Write\ModelAttributeMapper` — never a hand-rolled snake-case loop, of which there
  were four. `method_exists('toModelAttributes')` is still honoured as a migration fallback, and
  `surgeon:audit`'s `beam.particle.undeclared-write-map` (advisory) is the burn-down meter that decides
  when both it and the snake-case fallback get deleted.
- **Tenancy floor.** [multitenancy.md](multitenancy.md) says the model doesn't know it's tenanted; the
  connection does. The floor test: **does this record index the churn, or participate in it?** Floor
  indexes; profile participates. Every central pin carries `@central-floor <category>` naming one of
  `kernel`, `tenant-isolation`, `query-engine`, `registry-runtime`, `auth`, `billing-wall` —
  `surgeon:audit` reports the uncited ones (advisory).

## Before you design any I/O surface, run this

```
XDEBUG_MODE=off herd php artisan popcorn:registries --json
```

The index of indexes: declared registry roots, entry types, duplicate and empty-registry policies,
and optional descriptions of their purpose and use. Available from any beam,
satellite, or tower package or site. Describing one registry opts your package into a **gate**: it
must then describe *all* of its registry-shaped singletons, and `surgeon:audit` reports the ones it
left out.

`splicewire:beam:undeclared-surface` then writes the negative-space artifact (live surface minus
declared set); `--check` fails only on an **increase**. Three legs exist — HTTP, MCP tools, Inertia
props — but the committed artifact holds the HTTP leg's rows only, so read that number as the HTTP
surface, not the estate total; the other two report through `surgeon:audit --json`.

## Finding the commands at all

```
XDEBUG_MODE=off herd php artisan list splicewire --format=json
```

**This is the canonical form.** `artisan splicewire list` prints the same listing, but only because
Symfony resolves a bare namespace argument to the list command — the trailing word is ignored and
**`--format=json` is silently dropped**, which is exactly the flag an agent needs.

## Authorization is per transport

An op declares `ability:`; `AbilityResolver` answers it (`Gate` with a subject, `entitlement:<ability>`
without), and the **transport owns the deny shape** — HTTP throws 403, MCP omits the tool from
`tools/list`. **Command-line invocation is ungated by policy**: `php artisan …` reaches no resolver and
is always allowed. Command abilities exist only for the **MCP projection** — that gate gates the
*agent*, not the operation.

A **scoped credential fails closed** (ADR-0109 as amended by fleet ADR 0006, `rushing/splicewire-beam-runbook`
`docs/adr/0006-a-credential-scope-fails-closed-and-machine-tokens-are-never-unscoped.md`): for the request's
authenticated principal acting with a scoped credential, every Gate decision is **the principal may AND the token
carries the decision's name**, and a decision with no name refuses the token. The scope comes from the permission
cascade's `CredentialScope` seam, so a session, a `['*']` token, a guest and MCP over stdio are unchanged. The rule
lives in the cascade (`Rushing\PermissionCascade\Authorization\CredentialScopeGate`; credential-scope 02 moved it down
from beam), and beam keeps only its **registration**: the first `Gate::before`, attached the moment the Gate resolves
(ahead of spatie's and a host's), with its refusals coded through `AccessError` (`credential_scope_unnamed_decision`,
`credential_scope_name_not_carried`, a 403).

A decision's name: a flat permission name is itself; otherwise a name registered in the cascade's `DecisionNames`
(the package that owns the decision registers it: beam-market names `reviewMarketListing`); otherwise the names the
subject's policy declares (`NamesDecisions`; `BaseModelPolicy` names its rungs `{model}.{action}`, `{model}.{id}.{action}`,
`{model}.own.{action}`, `{model}.shared.{action}`); otherwise the derivation `{model}.{verb}` / `{model}.{id}.{verb}`
for a verb on a model subject. A carried name only admits the decision: the policy still decides for the principal,
and every permission it asks is narrowed in turn. A host's allow-all `Gate::before` (the flagship's Root) answers through
`CredentialScopeGate::superuser()`, and a Root arm inside a policy through `superuserMay()` (strict names only).
`AbilityResolver` still asks a cascade policy directly under a scope (36).

Not narrowed, on purpose: the **entitlement plane** (`entitlement:{key}`, a plan feature, not a permission; MCP's tool
gate asks it, so MCP calls are not narrowed). Under a scope an entitlement check is answered **principal-only**,
including the permissions its definition asks (the flagship's `entitlement:analytics.view` asks `analytics.view`;
`analytics.view` asked directly stays narrowed). Also not narrowed: a **check for someone other than the acting
principal** (the acting principal is any user an already-resolved guard holds, a named `sanctum` guard included, or the
default request user). With beam-accounts' `scope_enforcement` OFF, a scoped token is refused at authentication
(ADR 0006 C5), so "off" never means "unscoped".

The inventory of sites a token call can reach (beam, tower, the flagship and the beam packages they compose; the
gap-assessment-build 39 proof cites each file; credential-scope 02 and 05 the changes). The fleet-wide record, every
repo and every decision with its name, is the permission cascade's `docs/credential-scope-decision-inventory.md`:

| Site a token call can reach | status | Why |
|---|---|---|
| Op `ability:` / frame affordance (`AbilityResolver`): flat name, cascade verb | narrowed | 36; and the gate `before` |
| Controller `Gate::authorize('x.y')`, `can:x.y` routes, `Gate::define`d flat names | narrowed | the name is the ability |
| Any policy verb on a model, in or outside the cascade (membership, ownership, participant and seller arms included: `RulePolicy`, `EntitySectionRevisionPolicy`, `EntityObligation/Registration/AssessmentPolicy::view`, `TenantSyncPolicy`, `MessagePolicy`, `TokenPolicy`, `UserPolicy` self arm, `MembershipPolicy`, `SavedFilterPolicy`, calendar `ActionPolicy`, `SellerRepoAuthorizationPolicy`) | narrowed (fails closed) | derived `{model}.{verb}` / `{model}.{id}.{verb}`, or the policy's declared names; ADR 0006 C2. Each package's naming of these is credential-scope 05 |
| `BaseModelPolicy` rungs that ask no permission: steward, morph owner, grants, reach tier | narrowed | the action's or the rung's (`.own.`, `.shared.`) name |
| `BaseModelPolicy::scopeForUser()` (a listing's row scope; tower `ThreadPolicy` copies it) | narrowed | the morph owner's inherent rows by `{model}.view` / `{model}.own.view`, the tier and grant rows by `{model}.view` / `{model}.shared.view` (credential-scope 05) |
| tower `TenantMemberReadPolicy` (a `ResourceReadPolicy`, asked outside the Gate): the member arm and the machine arm | narrowed | both by `{key}.view` (machine arm gap-assessment-build 36, member arm credential-scope 05) |
| Any other particle resource `readPolicy` (beam `AuthenticatedReadPolicy`, `ResourceReadGuard`'s other admissions: a tenancy or declared row scope, a policy with no `viewAny`, a hard realm entitlement, an `entitlement:` read gate) and a relative-mount list | narrowed | at one seam: `ResourceReadGuard::inspect()` asks `inspectScopeFor()` whenever the admission did not go through a narrowed Gate decision (a non-entitlement declared ability, `viewAny`), so the token carries `{key}.view` or the model's `{model}.view` (`readNames()`); `ParticleController::index` asks it on a relative mount. Every registered resource offers `{key}.view` to the widest token set. credential-scope 07 R1 |
| Bespoke Frame handlers (`SavedFilterResourceHandler`; tower `ConduitResourceHandler`, beam-commerce `BillingLedgerHandler`), `GET /me`, filter options sources that read another model | narrowed | Frame's socket asks a handler no read question, so each read calls `ResourceReadGuard::authorizeScopedRead()`; a new bespoke handler must too. `GET /me` asks `me.view` / the user model's `view`; an options source registered under `filter-options:{ref}` in `DecisionNames` is asked by `ResourceFilters::options()` before it runs. credential-scope 07 R5 |
| A subjectless `Gate::define` verb, a policy over a non-model subject | refused unless registered | no name; `DecisionNames` (beam-market `reviewMarketListing`) |
| Host befores that grant through `site.edit` (flagship `ux.author`, tenant manifest `viewAny`, tenant records) | narrowed | the outer decision's name, then `site.edit` |
| Flagship Root `Gate::before`; Root grants inside policies (`RunnerTransformPolicy`, beam-accounts `UserPolicy`, tower `ConduitPolicy::before`, beam-market `reviewMarketListing`) | narrowed | `superuser()` / `superuserMay()` |
| beam-accounts `InvitationPolicy` team-role fallback | narrowed | `superuserMay()` to `invitation.create` / `invitation.delete` |
| `entitlement:{key}` (`can:entitlement:exec.view`, `RequireRootRole` → `entitlement:os.operate`, MCP tool gate, realm doors) | exempt | entitlement plane, answered principal-only (ADR 0006 C4) |
| `tokenCan()` gates (`provision.tenant`'s `tenant:provision`, `consume.engine`'s `engine:consume`), the federation resolve grant | exempt | the credential's own abilities, inert to the intersection (ADR-0109 2026-09-01) |
| Flagship hop issue (`HopController::issue`) | refused for any scoped token | the exchange ends in a `*` login token (ADR 0006 C9) |
| Role and membership checks outside the Gate: tower `TenantSyncController` Root arm, `KnowledgeGraphController` corpus re-anchor, `TenantIndexController`; flagship `AuthorizeTenantProvisioning` Root arm, `RequireAdminRole`, `ChooserController`, `RoleReachabilityProbe` | narrowed | asked of the scope by name (`CredentialScopeGate::carries()` / `authorizeCarried()` / `superuserMay()`: `tenants.sync`, `concept.update`, `tenant.view`, `tenant:provision`, `tenant.administer`) or routed through a named Gate decision (the chooser's `view` on the reader's own record); credential-scope 05 |

## Reference implementations

- **`splicewire/splicewire-app` — the reference for depth.** The most mechanisms in one place, and the
  biggest coverage backlog. Read it to see what a mechanism looks like fully exercised.
- **`splicewire/audiostud` — the reference for conformance.** Read it to see what a converged repo
  looks like. Do not study conformance in the deepest repo; it is the lowest-conformance one.

## Naming

Do not rename things *toward* "Particle" to signal alignment. The word's value is that it names
something specific — registry-reachable, permission-bearing, codegen-visible. Every non-particle
borrowing it makes the audits harder to write and the term less useful to the next agent.

## Shared Data-declared particle storage

ActorOwnedParticleBacking stays the per-user default. WorkspaceSharedParticleBacking and CentralParticleBacking select shared ownership by backing type, without a discriminator on ParticleResource. Declare an explicit write ability and SharedParticleAccess read policy; reads check the same ability, and no mode grants guests access. Workspace identity comes from TenancyContext, never the request payload. Central storage uses its central connection even with a tenant initialized. The generator offers --ownership=actor|workspace|central and requires --write-ability for shared modes. These types reuse the existing schema and write pipeline; envelope fields remain server-managed.

Classify ownership with `BackingResolver::ownershipModeOf()`, which returns `?ParticleOwnershipMode`; never test `is_a()` against backing classes directly.
