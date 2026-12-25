<?php

use Splicewire\Beam\Http\ArrayResponseEnvelope;
use Splicewire\Beam\Models\BeamParticle;

return [

    // Package-owned root (ADR-0243); the expand batch mounts it alongside the old root.
    'api_root' => 'beam/core',

    /*
    |--------------------------------------------------------------------------
    | beam substrate
    |--------------------------------------------------------------------------
    | The app-substrate rung. This config is intentionally near-empty at mint:
    | beam boots headless and the leaf-extraction tickets (07-10) populate it as
    | the generic schema-record / media traits and host-hook registries land.
    |
    | beam depends on nothing above it — frame (the editor rung) depends on beam,
    | never the reverse (ADR-0082). Keep host/editor concerns out of this file.
    */

    /*
    | Swappable models (Spatie swappable-model pattern). A host that composes the beam
    | traits on its own particle model points this at its subclass.
    |
    | The generic REFERENCE model was retired (ADR-0138 amendment): a submission is
    | exactly one thing — a BeamSubmission (a beam particle) homed in beam-core. The
    | two-model split was created-but-never-read; the FC-15 reference precedent is reversed. Renamed
    | record → particle (ADR-0151); the retired `SchemaRecord` reverse-alias shim was
    | removed at T09, so this key names the canonical BeamParticle directly.
    */
    'models' => [
        'particle' => BeamParticle::class,
    ],

    /*
    | Table names, illustrative. The AUTHORITATIVE resolver is Beam::table($name) =
    | `table_prefix . $name` (below / ADR-0151) — a model's getTable() calls it, it does not
    | read this list. "shared" means shared CODE, not a shared database — every app that
    | consumes beam gets its own tables; a multi-tenant host owns tenant-guarded copies so
    | particles land in the tenant schema, not central.
    */
    'tables' => [
        'particles' => 'beam_particles',
    ],

    /*
    | The optional generic PUBLIC INTAKE door (beam-write-pipeline ticket 04 / ADR-0150). A host mounts
    | this to accept anonymous intake submissions with no controller of its own — or leaves it OFF and
    | calls RecordWriter from its own controller. It is deny-by-default: nothing is anonymously writable
    | unless a schema stem is explicitly listed in `public_schemas`.
    */
    'intake' => [
        // Mount POST /beam/intake/{schema}. Off by default — the door is opt-in.
        'enabled' => false,

        // URL-safe slug => the schema stem (or absolute $id) it resolves. The route addresses an intake
        // surface by its slug; the slug maps to a registered schema. A slug absent here (and not itself
        // a resolvable stem) is a 404. Being addressable is NOT being public — see `public_schemas`.
        //
        // Named `forms` until beam-facade ticket 126. There is no such thing as a form schema (ticket
        // 41) — a form is a rendering/intake MODE of a schema — so a key holding "the forms" was the
        // last surviving fragment, in config, of the slug→schema registry that ticket deleted three
        // host forks of. `slugs` is the vocabulary this map's own reader already used. A host still
        // publishing the old key is REPORTED by IntakeDoorAudit rather than silently ignored, because
        // the failure mode is a 404 on every submission.
        'slugs' => [],

        // The allow-list: schema stems (or versioned $ids) a stranger may submit. Empty ⇒ nothing is
        // publicly submittable (the safe default; a bad default here would silently open write access).
        // A schema that resolves but is absent here is refused (403) by the deny-default gate.
        'public_schemas' => [],

        // Honeypot bot defence, ON in this publishable config: the door refuses (with a silent 201, persisting nothing)
        // only a request whose honeypot field is FILLED. An absent or empty field passes, so a client that never sends it
        // is unaffected. Page forms (laravel-beam-ux's IntakeForm) always send it. A host that published this file keeps
        // its own value, and `beam:doctor` warns where page forms are offered with it off.
        'honeypot' => [
            'enabled' => true,
            'field' => 'website',
        ],

        // Route throttle, "{maxAttempts},{decayMinutes}".
        'throttle' => '5,1',
    ],

    /*
    | The HTTP wire surface the generic particle controllers answer through.
    |
    | `envelope` names the {@see \Splicewire\Beam\Http\Contracts\ResponseEnvelope} implementation beam
    | resolves — the OUTERMOST layer of the wire contract, and therefore of the generated TypeScript, the
    | OpenAPI spec and the client SDK that are all built on it. Beam ships TWO:
    |
    |   · ArrayResponseEnvelope  — a plain `{ data: … }` / `{ data, limit, offset, total }`. THE DEFAULT,
    |     and it stays the default: a headless beam host must get working particle responses with no host
    |     wiring at all.
    |   · ResponseBodyEnvelope   — the richer `{ success, message, data, … }` over beam's `ResponseBody`.
    |
    | ⚠️ This is a CONFIG key rather than the container bind it replaces (particle-manifest-repatriation
    | ticket 04), and the difference is auditability. Measured across `~/Herd/*` on 2026-09-01: exactly one
    | host bound the port, so `~/Herd/splicewire-app` answered `{ success, message, data }` and
    | `~/Herd/tower` answered `{ data }` — same package, same routes, divergent wire contracts, decided by
    | which provider a host happened to run, with nothing able to say so. A bind cannot be reported on
    | without booting and resolving; a key can, and `ResponseEnvelopeAudit` reads this one.
    |
    | Read at RESOLVE time, not stamped at register(), so a package composing beam (tower does exactly
    | this) can set it from its own register phase whatever the provider order. A host that genuinely
    | wants a THIRD shape may still bind the port directly — an explicit bind outranks this key.
    */
    'http' => [
        'envelope' => ArrayResponseEnvelope::class,
    ],

    /*
    | RETROFIT SEAM (beam-particle-rename ticket 01). Every Beam table name is `table_prefix . $name`,
    | resolved in ONE place ({@see \Splicewire\Beam\Facades\Beam::table()}). A greenfield/satellite host keeps
    | the default `beam_`; a RETROFIT host dropping Beam into a pre-existing Laravel app changes this ONE
    | value (`''`, `acme_beam_`, …) so Beam's generic-noun tables never collide with the host's own
    | `posts`/`teams`/`categories`. No table is renamed by this knob yet — later tickets route model
    | `getTable()` + migrations through the helper.
    */
    'table_prefix' => 'beam_',

    /*
    | The schema-definition store's read/write source order (consumed by the registry collapse, T02):
    | an ordered list, e.g. ['fleet','db','file'] or ['file'] (filesystem only). Reads are
    | first-hit-wins, so ORDER IS LOAD-BEARING (ADR-0192 §4): `fleet` — the committed fleet-wide
    | conformance artifacts (vocabularies), contributed via the SchemaSources registry — sits AHEAD
    | of `db` so a tenant registration can never shadow a fleet artifact; ordinary content schemas
    | keep tenant-override (db over file). NOTE: FilesystemSchemaRegistry globs one directory
    | NON-recursively, which is why a fleet artifact needs its own tier + directory — it cannot
    | live in a `lifecycle/fleet/` subdirectory of the `file` tier.
    */
    'schema' => [
        'sources' => ['fleet', 'db', 'file'],

        // The tier `register()` WRITES to. Declared separately from `sources` because that list is a
        // READ precedence order and the two are not the same question (beam-facade ticket 150).
        //
        // ⚠️ This key exists because conflating them was a live multi-tenancy defect. `register()` used
        // to target `sources[0]`; once `fleet` was prepended above for read precedence, every tenant's
        // runtime registration began landing in the shared, git-tracked, publicly-served
        // `resources/schemas/fleet` — one directory per DEPLOYMENT, since tenancy bootstraps the
        // database, cache, queue, permissions and circuit but NOT the filesystem. Tenant A's schema then
        // shadowed tenant B's own `beam_schemas` row of the same `$id` (fleet is read first), and
        // write-once let A permanently 409 B out of registering it.
        //
        // `db` is the correct default: a runtime registration is tenant-owned and belongs in the
        // tenant-scoped table. A host whose `sources` do not include this key falls back to
        // `sources[0]` — so a `['file']`-only host keeps writing to its filesystem tier and needs no
        // override. Build-time writers that genuinely target a specific store name it explicitly via
        // `BeamSchemaRegistry::registerIn()`.
        'write_source' => 'db',

        // The committed fleet-artifact directory the default `fleet` tier reads (host-overridable).
        // Relative to resource_path() unless absolute.
        'fleet_path' => 'schemas/fleet',
    ],

    /*
    | Tenancy mode, answered by the `splicewire:beam:install` wizard (beam-particle-rename ticket 10): "single" (one
    | database) or "multi" (tenant-scoped). Declarative only — a multi-tenant host still wires its own
    | tenancy package; this records the operator's intent so tooling can branch on it.
    */
    'tenancy' => 'single',

    /*
    | Attributed realms (realm-architecture ticket 08 slice D). The RealmRegistry ships three imperative
    | base realms (operator·tenant·user); a host CONTRIBUTES more — or overrides a base one — by placing a
    | `#[Realm]`-family attribute (`#[OperatorRealm]`/`#[UserRealm]`/`#[TenantRealm]`, or the generic
    | `#[Realm]`) on a realm-marker class and listing it here. Boot registration reflects each into a
    | RealmDefinition and registers it additively (last-wins by key). Realms are a small fixed set, so
    | this is an EXPLICIT class list — no filesystem scan (the retired RealmDiscovery did one).
    */
    'realms' => [
        // Explicit realm-marker class-strings to reflect and register at boot.
        'classes' => [],
    ],

    /*
    | Per-realm resource presentation overrides (RDU-03) — moved home from `frame.realm_resource_overrides`
    | (owner ruling 2026-10-18, architecture-pass A4-C5: frame shipped the key but never read it; this
    | package's RealmResourceRegistry is the reader, so this package ships it). A realm may PRESENT the
    | same resource differently — label, group, form, layout, a read-only gate — WITHOUT the declaration
    | ever naming a realm (declarations stay realm-agnostic; frame stays agnostic and is handed the
    | finished ResourceDefinition).
    |
    | Shape: ['<realm>' => ['<resource-key>' => ['<presentation-field>' => <value>]]].
    | Only PRESENTATION fields overlay (label, group, icon, section, navOrder, routeName, form, layout,
    | editData, policy, query, readOnly, deletable, editable, showable) — runtime fields
    | (model/data/hooks) never vary by realm. A non-null field overlays the base; an absent field inherits.
    |
    | Deliberately UNSET here: while this key is absent the provider falls back to the retired
    | `frame.realm_resource_overrides` spelling, so hosts that still set the old key keep working until
    | their migration lands. Setting this key (even to []) supersedes the old spelling entirely.
    |
    | 'realm_resource_overrides' => [],
    */

    /*
    | Realm entitlement gates (Frame OS ticket 08, ADR-0013 §4/§5). The RealmDefinition DTO carries no
    | gating (it is a shared schemastud shape); realm→entitlement gating rides HERE, keyed by realm key,
    | and is read by the RealmManifestProjector. Each entry: [ 'entitlement' => key, 'mode' => 'hard'|'soft',
    | 'upsell' => [...]? ]. Empty (the default) gates NOTHING — every realm always projects, so an existing
    | host stays byte-for-byte until it declares gates. Two modes:
    |
    |  - 'hard' → protection by construction: an unentitled principal does NOT see the realm at all (the
    |    descriptor is OMITTED from the projected manifest).
    |  - 'soft' → monetization: an unentitled principal STILL sees the realm, carrying `locked: true` + the
    |    `upsell` metadata, so a launcher can render it as lockable.
    |
    | Example:
    |   'operator' => ['entitlement' => 'app-operator', 'mode' => 'hard'],
    |   'studio' => ['entitlement' => 'go-songwriter', 'mode' => 'soft',
    |               'upsell' => ['title' => 'Go Songwriter', 'cta' => 'Upgrade']],
    */
    'realm_gates' => [],

    /*
    | Host IA (ux-walkthrough IA-6, UX-07). `plays` lists the cross-instance sides this host serves: 'hub' (it pairs
    | and operates other instances: Tower, the flagship), 'client' (it connects to a hub: a satellite), or neither ([]).
    | HostIa::serve() mounts a surface only for a side listed here and throws for any other. Null (the default) plays
    | every side, so a host that has not declared is unchanged.
    */
    'ia' => [
        'plays' => null,
    ],

    /*
    | Entitlement (feature-plane) wiring (Frame OS ticket 08, ADR-0013 §2). beam is the authority that
    | unifies the two authorization planes: it registers a Laravel Gate ability per known feature key
    | (`entitlement:{key}`) delegating to the entitlement gate, which consults the bound kernel
    | EntitlementResolver. The key universe is `array_keys(config('app.entitlements'))` ∪ these extra
    | beam-known feature keys (for a key a host has not mirrored into `app.entitlements`). Empty by default.
    */
    'entitlements' => [
        'keys' => [],
    ],

    /*
    | Attributed REST particle discovery (ADR-0116/0160) — the runtime twin of the #[ParticleResource]
    | `resources` config. A host declares a REST resource / named op ON its Data class with
    | `#[ParticleResource]` / `#[ParticleOp]` and lists the class here (or points `discover_paths` at its
    | Data directory) instead of hand-registering from a provider. Closures the attribute can't carry are
    | resolved from `public static` convention methods on the annotated class (scope/project/prepare/
    | afterWrite; handle/respond for an op). Empty by default — the imperative provider registration seam
    | still works and the two coexist. UNLIKE #[ParticleResource], this has no build-cache yet: a `discover_paths`
    | scan walks the filesystem each boot, so prefer the explicit `classes` list until the cache lands.
    */
    'particle' => [
        // Explicit #[ParticleResource]/#[ParticleOp] class-strings to reflect and register at boot.
        'classes' => [],

        // Filesystem paths scanned for annotated classes (dev convenience; no boot cache yet).
        'discover_paths' => [],
    ],

    /*
    | The converged per-resource discovery listing, `GET {mount}/discovery`
    | (api-surface-coherence 105, decided by 41 D1/D5/D6). Mounted on `booted()`, ONE per stamped
    | MOUNT — a resource live at two exposures gets two listings, each reporting only its own reach.
    | The population follows ROUTES, not registrations: a stamped key with no `#[ParticleResource]`
    | still gets a listing, and a registered resource with no route does not.
    |
    | `probes` is how a host teaches the listing about its OWN middleware. Beam reads `auth` and
    | `can:` itself; `require.admin`, `entitlement:*` and friends are host predicates it has never
    | heard of, and it does not guess — an alias with no probe is treated as REACHABLE, so a missing
    | probe over-lists rather than silently hiding a route. Middleware alias => ReachabilityProbe
    | class-string.
    */
    'discovery' => [
        'enabled' => true,

        'probes' => [],
    ],

    /*
    | The publishable-event catalog (api-surface-coherence ticket 40). `EventTypeRegistry` is the
    | accumulator; `#[BeamEvent]` is a FEEDER onto it, never a second store. Both keys are empty by
    | default and the scan is skipped entirely when they are — a fresh beam host still gets the
    | `{resource}.persisted` fan-out over its own particle resources, which needs no config at all.
    | Registration throws on the name grammar and on a missing subject — facts about the DECLARATION.
    | Whether a name's prefix is a live resource key is a fact about the HOST, so it is advisory:
    | `splicewire:beam:doctor` reports it (`events.catalog-prefix`) and boot never refuses over it.
    | As a throw it took a host off the air; see api-surface-coherence ticket 91.
    */
    'events' => [
        // Explicit #[BeamEvent]-annotated event class-strings to reflect and register at boot.
        'classes' => [],

        // Filesystem paths scanned for #[BeamEvent] classes (dev convenience; no boot cache yet).
        'discover_paths' => [],
    ],

    /*
    | The registry-conformance ratchet (registry-kernel ticket 35). `artifact` is the committed JSON
    | `splicewire:beam:registry-conformance` writes and `--check`s — the accountability surface for every
    | registry-shaped class this host composes and its disposition.
    |
    | `tracker_path` is the ROOT of the fleet's file-backed issue tracker, and it exists for exactly one
    | check: a `deferred` disposition names an open ticket, and a deferral outliving its blocker is the way
    | that bucket rots into permanent permission. Left null, that staleness check reports the number of rows
    | it could not verify rather than passing them — an unanswerable question is named, never answered by
    | default in either direction. It is a per-machine absolute path, so it belongs here and never in the
    | committed artifact, whose ticket references are relative to it.
    */
    'registry_conformance' => [
        'artifact' => env('BEAM_REGISTRY_CONFORMANCE_ARTIFACT'),
        'tracker_path' => env('BEAM_TRACKER_PATH'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Family Tailwind scan (the two advisory @source/token audits)
    |--------------------------------------------------------------------------
    |
    | Where `FamilySourceCoverageAudit` and `FamilyTokenContractAudit` look. Every key has a working
    | default and exists only so an unusual host shape (a second frontend, a non-standard Vite config
    | path) can be named rather than silently missed — the flagship's app is `ui/src`, not
    | `resources/js`, and a scan pointed at the wrong tree returns a small non-zero result that reads
    | like a real answer.
    |
    | `css_roots` are searched for Tailwind **v4** entries (`@import "tailwindcss"`); a v3 host has no
    | `@source` and is out of the population. `plugin_markers` are what "the list is derived" looks
    | like in a Vite config — the audit's post-migration branch, satisfied by
    | `familySources()` from `@schemastud/seam/vite`.
    */
    'tailwind' => [
        'css_roots' => ['resources', 'ui', 'src'],
        'vite_configs' => [
            'vite.config.ts', 'vite.config.js', 'vite.config.mjs', 'vite.config.mts',
            'ui/vite.config.ts', 'ui/vite.config.js',
        ],
        'plugin_markers' => ['familySources', 'familyDistSources', 'vite-plugin-family-sources'],
        'file_cap' => 4000,
    ],

    /*
    |--------------------------------------------------------------------------
    | particle resources
    |--------------------------------------------------------------------------
    | What this host says about the particle resource surface, read by
    | `BeamServiceProvider::discoverResources()` and the registry binding beside it.
    |
    | ⚠️ TWO keys of this section are DELIBERATELY NOT DECLARED HERE, and adding them would be a
    | regression rather than a tidy-up. `classes` and `discover_paths` are read as
    | `config('beam.core.resources.classes', config('frame.resources', []))` — the second argument is
    | a FALLBACK TO FRAME'S CONFIG, and a `config()` default fires only when the key is ABSENT.
    | Writing `'classes' => []` here would make the key present-and-empty at every host and silently
    | delete the frame fallback for the hosts still using it. Declare them in a HOST's published copy,
    | never in this package default.
    |
    |   classes         list<class-string>  explicit #[ParticleResource] classes, registered FIRST —
    |                                       so they LOSE to anything registering the same key later
    |                                       (see ListedResourceDisplacementAudit before adding one).
    |   discover_paths  list<string>        filesystem paths scanned for #[ParticleResource].
    */
    'resources' => [

        /*
        | ADDITIVE realm membership — `realm => [resource key, …]`, unioned on top of
        | `config('frame.realms')` rather than replacing it (particle-manifest-repatriation ticket 02).
        |
        | It exists because `frame.realms` belongs to FRAME: a host with one membership fact to add had
        | to publish frame's config and restate the whole map, i.e. restate in order to extend — and the
        | flagship went further and re-bound the whole `ParticleResourceRegistry` singleton to seed it,
        | which is how that host ended up passing one collaborator to a two-collaborator constructor.
        | Declare the delta here instead; beam's own binding feeds both sources through the same
        | idempotent `loadRealmMap()`.
        |
        | Empty by default and inert when empty — 20 of the 21 `~/Herd` roots declare no realm map at
        | all, and membership at those hosts is byte-for-byte what it was. The imperative twin, for a
        | fact a host can only compute at runtime, is
        | `app(ParticleResourceRegistry::class)->loadRealmMap([...])` from the host's own boot(); it is
        | additive and idempotent too, and membership is computed on read, so a late seed still lands.
        |
        | Rung 2 of two: realms named at a resource's own `register($resource, ['operator'])` WIN over
        | anything this map says for that key.
        */
        'realm_map' => [
            // 'operator' => ['plans', 'tenants'],
        ],

    ],

    /*
    | Where this host's MARKETING COPY lives, for `beam.marketing.sample-claim` (competitive-landscape
    | ticket 06). Empty by default and inert when empty: beam ships no default population, and an
    | unconfigured host reads INCONCLUSIVE rather than clean — "no copy configured here" and "the copy is
    | correct" must not be the same reading.
    |
    | Two kinds of source, because the disk file is not the page. `paths` globs reach island source and
    | markdown. `providers` are `Splicewire\Beam\Doctor\Support\MarketingCopySource` class-strings, and they
    | are how a host reaches copy that is not a file at all — at `splicewire/splicewire` the prose bullets
    | live in a ~49 KB `beam_particles` payload whose disk neighbour (`resources/js/content/page/beam.tsx`)
    | is an OUTBOUND PROJECTION written on Publish. Point this at both, or the audit scans a projection and
    | passes while the served page is wrong.
    |
    | `attribute_namespaces` is where a bare attribute short name in a sample is looked for, ON TOP of
    | beam's and spatie/laravel-data's. A sample naming a host's own attribute needs its namespace here or
    | the audit reports it as undefined.
    */
    'marketing_copy' => [
        'paths' => [
            // 'resources/js/components/marketing/*.tsx',
        ],

        'providers' => [
            // App\Doctor\BeamPageParticleCopy::class,
        ],

        'attribute_namespaces' => [
            // 'App\\Attributes',
        ],
    ],

    /*
    | Surgeon audits owned by beam-core that a HOST needs to steer.
    |
    | `model_surface_coverage.exclude_models` — `ModelSurfaceCoverageAudit` reports every concrete
    | Eloquent model (this host's own `app/`/`src/`, plus each family package it composes) carrying no
    | `#[ParticleResource]`. "Every model should have a resource" is false as stated — a pivot, a lookup
    | table, an aggregate's private detail all legitimately have none — so this is the host's place to
    | say so once, in writing, and stop being asked.
    |
    | ⚠️ HOST tier on purpose. `MorphAliasCoverageAudit::EXEMPT` is the wrong prior art to copy: it is a
    | package `const`, so excusing YOUR model would mean editing beam. The host-tier idiom is a config
    | key, exactly as `beam.client.surgeon.sdk_hook_migration.exclude_dirs` already is.
    |
    | Empty by default, and empty means "nothing excused" rather than "nothing to excuse": the audit is
    | advisory in every state and never fails a build, so an unconfigured host reads a backlog, not a
    | gate. Excluding a model is a claim that it is deliberately internal — write the reason beside it.
    */
    'surgeon' => [
        'model_surface_coverage' => [
            'exclude_models' => [
                // App\Models\FeatureFlagUser::class,   // pivot; no surface of its own
            ],
        ],
    ],

    /*
    | Config overrides (ADR-0245 §9; config-sections ticket 05). The operator tier's published overrides are
    | re-applied when the published-state token changes; the token lives in this cache store. Name a store
    | that every process shares and that is NOT tenant-tagged (a central store); null reads the host's
    | default store. With a working cache a publish reaches the very next request or job. When the cache
    | cannot be READ, the published overrides are read uncached (root ruling df42bf60). When a cache WRITE
    | fails, long-lived processes (Octane, queue workers) pick the publish up within `recheck_seconds`, the
    | most often each process re-derives the token from the override store, and the publish response and
    | the log say so; 0 re-derives on every request, job or command, so even a failed write reaches the
    | very next one (root ruling (A), row 64e24681, 2026-11-15). Only an override store that
    | cannot be read falls back to the package and host tiers; boot never fails on either.
    |
    | `tenant_ability` (config-sections ticket 07): the Gate ability that lets a tenant user read and write
    | their workspace's TENANT tier through `beam-config` while a tenant is initialized (a workspace admin's
    | ability, say). Null, the default, lets no tenant user in: the tenant Config area stays closed until the
    | host names who may use it. Outside a tenant `beam-config` keeps asking `entitlement:os.operate`.
    | Its env name carries this file's prefix (BEAM_CORE_, launch 225 B2); it was BEAM_CONFIG_OVERRIDES_TENANT_ABILITY,
    | which no baseline holds. A host that publishes its own core.php keeps reading whatever name it wrote there.
    */
    'config_overrides' => [
        'cache_store' => env('BEAM_CONFIG_OVERRIDES_CACHE_STORE'),
        'recheck_seconds' => (int) env('BEAM_CONFIG_OVERRIDES_RECHECK_SECONDS', 30),
        'tenant_ability' => env('BEAM_CORE_CONFIG_OVERRIDES_TENANT_ABILITY'),
    ],

    /*
    | `beam.install.desired-state` — what a correct beam-tier install produces (prove-the-beam-starter
    | 01/12). See {@see \Splicewire\Beam\Surgeon\InstallDesiredStateAudit}; the requirements themselves
    | are R1–R7 and are NOT configurable, because they are the definition. What a host steers is only
    | WHERE the audit points its three host-shaped probes.
    |
    | Every value below is also the audit's own inline default, so a host on a published copy of this
    | file from before the audit existed reads exactly the same thing. Nothing here is a threshold, and
    | the recorded figures deliberately have none (ruling 4).
    */
    'install' => [
        // The publish tags whose config file `splicewire:beam:install` publishes into this host, or ['*'] for all.
        // By default none is: an unpublished package config reads the package's own file (mergeConfigFrom), so a
        // key the package adds later reaches this host too. Publish one only to customize it; once published, it
        // is this host's file and install never overwrites it without --force.
        'publish_config' => [],

        'desired_state' => [
            // R5. Site-realm paths that must resolve to a published entry for a GUEST. A host serving
            // no docs sets this to [] and the requirement reports "nothing probed" rather than a warn.
            'docs_paths' => ['docs', 'docs/api', 'docs/mcp'],

            // R6. The auth-gated frame surface a guest must be REDIRECTED from rather than 500'd on.
            'frame_probe_path' => '/frame/resources/tokens',

            // R3. `composer ci:check` is never run by the doctor — it runs a whole suite. This is where
            // a host may leave a RECORD of the last run: {"exit":0,"at":"<iso8601>","commit":"<sha>"}.
            // A record whose commit is not this tree's HEAD is reported stale, never as a pass.
            'ci_check_record' => storage_path('app/beam/ci-check.json'),
        ],
    ],

    /*
    | The ceiling on the derived graph read operations (graph-operations 02, D5). A resource whose
    | backing implements {@see \Splicewire\Beam\Particle\Backing\GraphsRecords} gets four read operations
    | (`graph`, `graph.cycles`, `graph.neighbours`, `graph.path`) without declaring them, and these are
    | the limits every one of them enforces — depth of traversal and node count of the answer.
    |
    | They are a REFUSAL boundary, not a silent truncation (D5): a request that asks beyond a limit, or a
    | scoped set too large to load within it, is refused with {@see \Splicewire\Beam\Graph\Data\GraphRefusalData}
    | naming the limit, never quietly trimmed. The owner accepted this snapshot ceiling for the first
    | version; a traverse-native driver that lifts it stays nominated (PLAN.md D5). A host tightens or
    | loosens the two numbers; it does not turn the gate off, because an unbounded graph read is the
    | failure mode the ceiling exists to deny.
    */
    'graph' => [
        'max_depth' => (int) env('BEAM_CORE_GRAPH_MAX_DEPTH', 10),
        'max_nodes' => (int) env('BEAM_CORE_GRAPH_MAX_NODES', 1000),
    ],

    /*
    | The single-host designation of `splicewire:beam:browser:record` (browser-journeys 35): true on the one
    | canonical record host, where the operator sets the variable, and false everywhere else. A host where it
    | is false never writes a screenshot baseline; it reports the drift it sees. It is read here, when config
    | loads, so a cached config is rebuilt after the variable changes.
    */
    'screenshot_record_host' => filter_var(env('BEAM_CORE_SCREENSHOT_RECORD_HOST'), FILTER_VALIDATE_BOOLEAN),

    // 'media'         => [ ... ]   // (ticket 08)
    // 'hooks'         => [ ... ]   // (webhook / sitemap / doctor registries)

];
