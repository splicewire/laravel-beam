<?php

namespace Splicewire\Beam\Particle;

use Closure;
use InvalidArgumentException;
use Rushing\Popcorn\Registries\BasicRegistry;
use Rushing\Popcorn\Registries\HasRegistryKey;
use Rushing\Popcorn\Registries\Key;
use Rushing\Popcorn\Registries\RegistryKey;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Agreements\Data\RequirementRefusalData;
use Splicewire\Beam\Agreements\RequirementDeclarations;
use Splicewire\Beam\Agreements\Requires;
use Splicewire\Beam\Particle\Subject\ActorSubject;
use Splicewire\Beam\Particle\Subject\ColumnSubject;
use Splicewire\Beam\Particle\Subject\NoSubject;
use Splicewire\Beam\Authorization\AbilityResolver;
use Splicewire\Beam\Doctor\RequirementRefusalDeclaredAudit;
use Splicewire\Beam\Doctor\UndeclaredAffordanceAudit;
use Splicewire\Beam\Doctor\UndeclaredInputAudit;
use Splicewire\Beam\Doctor\UngatedOperationAudit;
use Splicewire\Beam\Doctor\UngatedWriteOperationAudit;
use Splicewire\Beam\Http\Particle\ParticleOperationController;
use Splicewire\Beam\Particle\Attributes\UngatedWriteDeclarations;
use Splicewire\Beam\Particle\Delivery\DeliveryResolvers;
use Splicewire\Beam\Particle\Mount\ParticleMounter;
use Splicewire\Beam\Particle\Subject\OperationSubjectModel;
use Splicewire\Beam\Particle\Subject\RecordSubject;
use Splicewire\Beam\Particle\Subject\ResolvesOperationSubject;
use Splicewire\Beam\Particle\Subject\SubjectResolvers;
use Splicewire\Beam\Rendering\DeclaresDelivery;
use Splicewire\Beam\Rendering\ResourceRendering;
use Splicewire\Beam\Routing\HttpMethod;
use Splicewire\Beam\Routing\IdConstraint;

/**
 * A named operation on a particle resource, mounted at `{$method} /{resource}/{id}/{name}` by
 * {@see ParticleMounter::op()} and run by {@see ParticleOperationController}.
 *
 * `Particle::ops()` is the mounting door. The route uses the declared method and subject
 * coordinates; no legacy operation alias mounts.
 *
 * This generalizes the CRUD verbs to arbitrary named actions — the escape hatch that lets the bespoke
 * (bucket-D) controllers dissolve their *actions* while the framework supplies the cross-cutting plumbing
 * (routing, params validation, authorization, and — for a {@see OperationKind::Task} — the sync/async
 * convention). The `handle` closure is HOST-WRITTEN and may do anything a controller method does (it IS,
 * in effect, a controller method that the framework calls) — so a Laravel dev keeps writing ordinary code
 * and simply returns a job for a Task or a response envelope for a read/write.
 *
 * The {@see OperationKind} is what avoids over-engineering: read/write ops are plain sync calls; only a
 * Task rides the queue. A Task's `handle` returns a `ShouldQueue` job (the framework dispatches it sync or
 * async per `?async`) rather than doing the work inline, so the SAME operation can run either way with no
 * host branching — the `?async` dance controllers copy today (FragmentUrlBatch.run, Composition.*)
 * collapses to a convention. A Stream's `handle` instead receives an {@see Emitter} 4th arg and pushes
 * framed events down a held connection; the framework owns the `StreamedResponse` (ADR-0160).
 *
 * `input`/`output` are the op's DECLARED SHAPES — the invariant's second legal declaration site, mirroring the
 * `input`/`data` pair a {@see ParticleResource} already carries. Both optional, so an op that declares neither
 * behaves exactly as it did before the slots existed.
 *
 * `input` is THREE-STATE, and the third state is what makes the second auditable (api-surface-coherence
 * ticket 30):
 *
 *   - a **class-string** — the op accepts this payload, validated before `handle` runs and published as the
 *     endpoint's contract;
 *   - **`false`** — the op accepts NOTHING, deliberately. Enforced: a request carrying input on the op's
 *     axis is rejected rather than silently ignored;
 *   - **`null`** — UNDECLARED, which today means "accept anything, validate nothing". This is the residue,
 *     not a design: it is the state an op is in because nobody has looked at it yet.
 *
 * The axis `input` describes is the ROUTE's, not the declaration's: the mount chooses the HTTP
 * method, so the same declared class publishes as a request body on a write op and as query parameters on a
 * GET one. A declaration says WHAT is accepted; the mount says where it arrives.
 *
 * **`null` is scheduled to become a synonym for `false`** — a contract that is only binding when present is
 * not a contract. That flip is deliberately NOT made here. **The paragraph that used to stand in this slot
 * described a plan that changed and is corrected by api-surface-coherence 69 (2026-08-28):**
 *
 *   - Its figure is dead. It read *"zero of the estate's registered operations declare `input` at all"*.
 *     Live: **25 operations — 5 class-string, 19 `false`, 1 `null`.** Twenty-four of twenty-five declare.
 *   - Its coupling is dead. It promised the flip *"covers the resource axis in the same act"*. The two axes
 *     are **decoupled**, and in the opposite direction 65 predicted: the resource axis was the one that
 *     could not even SPELL `false` until 69 widened {@see ParticleResource::$input}, and it is the axis
 *     that carried a live forgery (`seller-repo-authorizations`). The op axis is the one that cannot flip.
 *   - Its gate is dead as written. *"The count of remaining `null`s reaching zero"* is **unreachable by
 *     construction**: `media.ingest`'s `null` is not undone work — beam-media owns the operation and the
 *     HOST owns what its request means, so any class named there would be a lie in another host. See
 *     `IngestMedia`'s own fourteen-line refusal.
 *
 * **What replaces it**, on {@see UngatedOperationAudit}'s precedent — the sibling
 * slot that asked this same question first, measured a constructor throw, and refused it because it would
 * fail BOOT: `input:`'s residue becomes a **counted, warn-level audit over both particle registries**, not
 * a reject. **That audit is {@see UndeclaredInputAudit}, built by
 * api-surface-coherence 117, and it IS the gate on this flip** — the paragraph you are reading is no
 * longer the gate, so the count is a check rather than a memory. It emits two checks, not one, because
 * the axes are decoupled: `particle.resource-input` counts REACHABLE write mounts derived from the router
 * per run, `particle.operation-input` counts this registry. The estate's own answer to *"what does
 * undeclared mean"* on the `ability:` axis was never *"rejected"*; it was *"COUNTED, loudly, until it is
 * zero."* The NAMED carve-out 69 promised is spelled in that audit's
 * `ACKNOWLEDGED` map — a key plus its reason, reported as acknowledged rather than outstanding, so no
 * fourth declaration state enters this attribute for the sake of one operation. `media.ingest` is its
 * one entry. Blast radius the audit exists to make visible, measured statically 2026-08-28: five
 * `#[ParticleOp]` declarations outside this host carry no `input:` (`laravel-beam-calendars` ×3,
 * `laravel-beam-rank` ×1, `laravel-satellite-training` ×1) — none with a deferral comment, so all five
 * read as omissions rather than decisions, which is the state `false` exists to distinguish.
 *
 * `output` is kind-dependent, and that asymmetry is deliberate rather than an inconsistency: a read/write/task
 * resolves ONE payload, so a single class-string says everything; a Stream emits a sequence of discrete typed
 * events under distinct wire names, so it takes `[eventName => [DataClass, ...]]` — the shape the `->streams()`
 * route macro already proved. One event name may cover several payload variants discriminated by a DTO field,
 * so the value is a LIST, not a single class. Collapsing a stream to one class would lose the event-name
 * dimension a client needs to narrow each listener.
 *
 * ## The key IS the registry key and the permission name — one string, three jobs
 *
 * An operation SELF-KEYS ({@see HasRegistryKey}) as `{$resource}.{$name}`, and
 * {@see ParticleOperationRegistry} stamps its declared root (`beam.particle.operations`) onto it. The
 * root is therefore never spelled here, which is what makes a rekey a one-line attribute change on the
 * registry rather than an edit at every declaration site.
 *
 * The separator moved from `:` to `.` (particle-operation-surface ticket 03). ⚠️ Note precisely what
 * that was and was not: `:` is LEGAL to {@see Key} (the segment charset was widened in registry-kernel
 * ticket 30), so `tenants:suspend` parses — as ONE segment. The colon was never a legality blocker;
 * the problem was FLATTENING. `tenants.suspend` is TWO segments, so
 * `matches('beam.particle.operations.tenants')` enumerates a resource's operations, a relation-scoped
 * operation extends naturally to `compositions.cells.approve`, and the key is the same dot-segmented
 * shape `Rushing\PermissionCascade\Support\PermissionNamer::assemble()` produces. The 1:1 alignment
 * between the registry key and the permission name is arithmetic, not convention —
 * see {@see permissionName()}.
 *
 * ## `ability:` is THREE-state, and the third state is what makes the second auditable
 *
 * Exactly the shape `input:` already ships, for exactly the same reason — an omission and a decision
 * must not be spelled identically:
 *
 *   - a **string** — the declared authorization token, checked before `handle` runs;
 *   - **`false`** — the operation is UNGATED, deliberately, and the declaration says so. The one live
 *     instance is `Splicewire\Beam\Accounts\Ops\StopImpersonating`, where any ability at all locks the
 *     operator inside the impersonated session: while impersonating, the acting principal IS the
 *     customer and holds none of the staff entitlements that authorized the swap. That op is why
 *     "every operation is gated" cannot be the rule and "every operation DECLARES" is;
 *   - **`null`** — UNDECLARED. Today this is skipped, which means ungated apart from route middleware.
 *     This is the residue, not a design.
 *
 * **`null` is scheduled to become the DERIVED permission name** ({@see permissionName()}) rather than a
 * bypass. The flip is deliberately not made here, and the reason is measured rather than cautious: 14
 * of the 21 operations registered in the flagship app declare nothing, none of their derived names
 * exists in any host's ability universe, and an undefined ability is a DENIED one (registry-kernel
 * ticket 27 D1 pinned that exact failure for the registry authorizer). Flipping in one act would 403
 * fourteen shipped endpoints rather than gate them. The gate on the flip is the count of remaining
 * `null`s reaching zero — which {@see UngatedOperationAudit} measures, so the
 * count is a check rather than a memory. That audit reports the graph reads
 * {@see \Splicewire\Beam\Graph\GraphOperations} derives as ACKNOWLEDGED, not residue, yet they stay
 * `null` by design (scope-gated by the read gate and the scoped store): a zero residue there does not
 * clear the flip, which must exempt them or 403 them under a derived token no host defines. This is the identical schedule `input:`'s own `null` → `false`
 * flip is under.
 *
 * ### ⚠️ On `kind: Write` that count IS zero, and the residue is now held there by a GATE
 *
 * Two things changed on 2026-08-31 (particle-write-surface ticket 02) and the paragraph above no longer
 * describes the whole slot:
 *
 *   - **The count.** Nine `kind: Write` operations declaring `null` at the flagship went to **zero**,
 *     each closed with its own gate-CLOSED regression test. The residue left behind was **four, and
 *     every one was `kind: Read`** (a concurrent session closed those four later the same day).
 *     Estate-wide, all 15 `~/Herd/*` roots that resolve this registry read `kind: Write` null = 0.
 *   - **The enforcement.** A new `kind: Write` operation declaring `null` no longer lands green:
 *     {@see UngatedWriteOperationAudit} reports `Fail` and is registered `gate: true`, so
 *     `splicewire:beam:doctor` exits non-zero; and {@see UngatedWriteDeclarations} answers the same
 *     question from SOURCE for a declaring package that has no host to boot.
 *
 * What that means for the flip itself, precisely, because it is easy to over-read: **the flip is still
 * not made, and on `kind: Write` it is now unnecessary.** A write op cannot reach `null` any more
 * without failing a gate, so `null` → `permissionName()` would be a change with no population. The flip
 * remains genuinely open for `Read`/`Task`/`Stream`, and for those it is still gated on
 * {@see UngatedOperationAudit}'s count — with the caveat the four survivors raise: a Read's gate is its
 * QUERY SCOPE ({@see OperationKind}), so `null` on a Read may be a correct declaration rather than
 * residue, and the flip cannot be made for Reads until that is settled one way or the other.
 *
 * ## Which authorization PLANE a declared ability is checked on
 *
 * {@see AbilityResolver} keeps two deliberately unequal planes, and `abilityModel:` is the discriminator
 * — also three-state, for the same reason:
 *
 *   - **`null`** — the resolved `{id}` instance is the subject ⇒ the per-action (policy) plane;
 *   - a **class-string** — that model is the subject ⇒ still the per-action plane, on a cross-model
 *     subject (`fragment_url_batch.run` authorizes `create` on `Fragment`, not on the batch);
 *   - **`false`** — NO subject ⇒ the subject-free ENTITLEMENT plane (`entitlement:{key}`).
 *
 * The third state is the declared override the derivation needs. Its live instance — the two
 * `ux.author` operations in `splicewire/laravel-beam-ux` — was flipped onto it
 * (particle-operation-surface ticket 08), and what the enumeration found there is worth keeping next to
 * the flag: the mismatched declaration had been answering CORRECTLY, by accident, in all seven hosts
 * that mount it. `BeamUxEntry` carries no policy anywhere, so Laravel's Gate fell through the
 * subject-bearing branch to the bare `ux.author` ability `beam-accounts` defines as
 * `fn ($user) => $user->can('entitlement:ux.author')`, and the surplus subject argument was silently
 * ignored by that closure. Both planes were measured identical, user for user, across 28 users in five
 * hosts, guests included.
 *
 * So `abilityModel: false` there bought no behaviour change — it bought the removal of two accidents
 * the right answer was resting on (no policy on the subject model; `beam-accounts` installed to define
 * the alias). That is the general lesson for this slot: a wrong-plane declaration does not have to be
 * OBSERVABLY wrong to be worth declaring right, and a fall-through that happens to agree is not the
 * same fact as a declaration that says so.
 *
 * ## `subject:` — WHAT the operation resolves before host code runs, and why `$model` stayed
 *
 * Subject means the CONTEXT an operation runs in, not what it hands back (particle-operation-surface
 * ticket 02), and it is a polymorphic slot rather than an enum — see
 * {@see ResolvesOperationSubject}. Four implementations ship; `null` means {@see RecordSubject},
 * which is what every declaration had implicitly, so the slot is a pure addition and no declaration
 * site moved.
 *
 * The fourth, {@see ColumnSubject}, is the one that has to be declared as an INSTANCE
 * (`subject: new ColumnSubject('token')`) rather than a class-string, because it is parameterised by
 * value — the column its `{id}` resolves against — and a class-string has nowhere to carry that. It
 * resolves ONE operation by a token / slug / external ref while its siblings on the same resource keep
 * resolving by id, which is a disagreement `ParticleResource::$routeKey` cannot hold: that slot is
 * resource-wide and says so.
 *
 * What the default now does differently is the point: it resolves through the RESOURCE's backing and
 * applies its declared `includes` / `routeKey`, rather than running a bare
 * `$model::query()->findOrFail($id)`. It applies the resource's explicit `operationScope`, falling
 * back to the full read `scope` when none is declared. That keeps tenant, owner, visibility and
 * resource-identity boundaries in front of the operation while permitting a declared split to omit
 * actor-relative list admission. The operation's own `ability` then decides authority for the
 * resolved subject.
 *
 * ⚠️ **`$model` was kept when `subject:` landed, but not for the reason once given here.** That
 * reason was: *"It has a real remaining job: it is the fallback subject class for an
 * operation registered against a resource key that is not a registered particle resource — the shape
 * `beam-accounts`' `Sharing::attachTo($resourceKey, $model)`, `beam-rank`'s `Resources::attachTo()` and
 * `beam-market`'s `market-products.*` all use, 13+ live sites."*
 *
 * **The 13+ was a count of DECLARATION SITES IN SOURCE, quoted as LIVE REGISTRATIONS**, and beam is
 * where it was written, so it propagated outward — `beam-market`, `beam-rank` and `beam-accounts` each
 * cite this file for it. Re-measured 2026-08-31 from booted registries at every `~/Herd` root (21
 * roots by realpath, 15 boot with beam): **107 registered operations, 0 anchors.** The three shapes
 * are now declared as real resources (ticket 19); `Resources::attachTo()` has zero call sites estate-wide and
 * `Sharing::attachTo()` has one, on a key its host registers normally. {@see RecordSubject}'s docblock
 * carries the full amendment.
 *
 * ## ⚠️ `$model` is DEPRECATED — the model is a property of the RESOURCE, not of the operation
 *
 * This follows from the reading above (particle-operation-surface ticket 18). An op names a `resource:`;
 * the resource names its `backing:`; the model is a fact about that backing. Stating it per-OPERATION
 * states a per-RESOURCE fact in a place where nothing checks the two agree — `market-products` named
 * `MarketProduct` four times, `beam-ux`'s two entry ops named `BeamUxEntry` twice.
 *
 * The precedent is shipped and one tier out: {@see ParticleResourceModelResolver} already exists so a
 * `#[ResourceFilter]` can omit `model:` and have it resolved *"from the `ParticleResource` already
 * declared under the same key"*. {@see OperationSubjectModel} is
 * the identical move for this declaration, and it is now the ONE read of "which model" — the two
 * subject resolvers and `ParticleIdConstraintKeyTypeAudit` all go through it.
 *
 * The slot is **nullable, defaulted, and last in the signature** rather than deleted, because these
 * packages are path-symlinked into one another through the co-dev overlay: a change here is live in
 * every consumer immediately, with no version boundary to migrate behind. So the estate moves a
 * declaration site at a time and the parameter deletes once the last one has. It moved to the END of
 * the constructor — safe because a sweep of every op declaration in the estate found **99 of 99 pass
 * it by NAME**, zero positionally.
 *
 * ⚠️ **The resource's backing WINS over a declared `$model`**, rather than the other way round. A
 * disagreement between the two is the duplication defect this deprecation removes, and the resource is the
 * side that owns the fact; preferring the op's copy would preserve the drift it exists to end.
 *
 * ⚠️ **The remaining population is a per-HOST figure and it is currently GROWING — do not read a low
 * census as evidence the flip is nearly free.** {@see ParticleOp}'s `$model` docblock used to quote
 * *"0 of 107 registered operations (2026-08-31)"*, and the shape of that error outlives the number: a
 * `model:` census is a fact about a host — how many ops it registered and how many declare the slot —
 * so a single figure in a package docblock is a category error whether or not it is accurate today.
 * Re-measured off the booted registries 2026-09-01: **11 of 36 at `~/Herd/splicewire-app`, 1 of 16 at
 * `~/Herd/tower`.** Ten of the flagship's eleven are NEW since that reading — particle-manifest-
 * repatriation 08 converted ten inline `new ParticleOperation(...)` registrations into `#[ParticleOp]`
 * classes and preserved `model:` at each, deliberately, for field-identity against the registration it
 * replaced. So the migration that is meant to retire this slot is currently FEEDING it: a faithful
 * conversion carries the deprecated declaration across. Re-measure per host before quoting.
 *
 * ## `signed:` — a validly-signed request is itself a credential
 *
 * Before this slot existed (api-surface-coherence ticket 95), beam had NO notion of a signed request,
 * and the gap bit the SAME operation twice through two different slots — which is the argument for a
 * declaration rather than a patch at either site:
 *
 *   - through `ability:`, because `AbilityResolver` only ever asks about an ACTOR, and the holder of a
 *     short-lived signed link is anonymous by construction. Declaring an ability would 403 the signed
 *     link before the handler ever ran, so `beam-accounts`' `LogInAsUser` hand-rolled the whole gate;
 *   - through `input:`, because `URL::temporarySignedRoute()` appends `?expires=…&signature=…` and
 *     {@see ParticleOperationController::rejectInput()} could not tell those from caller payload, so
 *     `input: false` would 422 every signed link.
 *
 * One declaration closes both. `signed: true` says *this operation accepts a validly-signed URL as an
 * admitting credential*, and the framework then:
 *
 *   1. treats a valid signature as satisfying `ability:` — the ability is skipped, not re-checked
 *      against a null actor (see {@see ParticleOperationController::invoke()}); and
 *   2. adds {@see SIGNATURE_PARAMETERS} to {@see frameworkParameters()}, so the signing pair is
 *      beam's parameter rather than the caller's on exactly the operations that can receive it.
 *
 * ### Why a slot, and not a fourth `ability:` state or a resolver plane
 *
 * Both alternatives were considered and both are wrong for the same underlying reason — *whose fact
 * is this?*
 *
 *   - **A fourth state on `ability:`** cannot express the live case. `LogInAsUser` has TWO legitimate
 *     callers holding DIFFERENT credentials: an anonymous signed-link holder and an authenticated Root
 *     operator. A state on `ability:` is exclusive with the ability, so it can express one or the
 *     other, never both. `signed:` is orthogonal precisely because the two credentials are.
 *   - **A third plane inside {@see AbilityResolver}** would break the one thing that class refuses to
 *     do: it never reads ambient authentication, because MCP over stdio has no ambient HTTP user — the
 *     actor arrives as an argument. A signature is a fact about a REQUEST, and the resolver has no
 *     request and must not acquire one. So the signature plane belongs to the TRANSPORT, next to the
 *     denial shape the transport already owns. The consequence is stated rather than hidden: MCP has
 *     no signature plane at all, and an op reached over MCP falls through to `ability:` unchanged.
 *
 * ### Deliberately two-state, where every neighbouring slot is three
 *
 * `ability:`, `abilityModel:` and `input:` are three-state because each is STAGING A FLIP — `null` is
 * residue with a scheduled meaning, and `false` exists so a reviewed decision is not spelled like an
 * omission. There is no flip scheduled here and there never will be: the safe default (no signature
 * credential) is permanent, so a `null` would only ever mean the same thing `false` does. Adding the
 * third state would be ceremony borrowed from a schedule this slot is not on.
 *
 * ### Sufficient, not required
 *
 * `signed: true` means a valid signature ADMITS; it does not mean an unsigned request is refused.
 * That is the shape the one live consumer needs (either credential admits), and it is the safe half:
 * an op that must ONLY be reachable signed is expressible today by mounting it behind Laravel's
 * `signed` middleware, which refuses before the controller runs. If a declared "signature required"
 * ever earns its place, it grows here as an enum on this slot rather than a second boolean.
 *
 * ### The scheme, and what it does NOT protect against
 *
 * There is no new signing scheme — this rides Laravel's, unchanged: `URL::temporarySignedRoute()`
 * mints and `Request::hasValidSignature()` verifies, `hash_hmac('sha256', $url, config('app.key'))`
 * compared with `hash_equals`. The secret is the host's `APP_KEY`; rotation is an `APP_KEY` rotation,
 * which invalidates every outstanding link at once and has no per-link revocation. **Replay is bounded
 * by expiry, not prevented**: anyone who obtains the URL before `expires` can use it, as many times as
 * they like. Making it single-use would need a per-link consumption ledger, which is a store beam does
 * not have and a different design; until then the mint-time TTL is the whole control, and it is stated
 * here so nobody reads `signed:` as more than it is.
 *
 * (Distinct from `Splicewire\Beam\Webhooks\HookSignature`, which signs beam's OUTBOUND webhook
 * deliveries with a per-hook HMAC secret. Same word, opposite direction, no shared machinery: that one
 * proves *we sent this*, this one proves *we minted this URL*.)
 *
 * ## `method:` and `idConstraint:` — route facts the declaration could not state
 *
 * particle-operation-surface tickets 11 and 14. Both are **moves, not inventions**: the verb and the
 * `{id}` constraint were already choosable, as `Particle::ops(…, ['method' => 'get', 'idConstraint' =>
 * 'uuid'])`, read by {@see ParticleMounter::op()}. What could not be said was *whose fact it is*. The
 * cost was measured before it was fixed: ten `method` mount sites across seven trees, and one
 * operation — `beam-ux-entry.body`, mounted by five hosts — restating `['method' => 'get']` five
 * times, once per host, for a verb that is a property of the read it performs and of nothing else.
 *
 * `null` on either slot preserves today's behaviour by construction, not by discipline: the mounter's
 * two branches were already `$options['method'] ?? 'post'` and `($options['idConstraint'] ?? null) ===
 * 'uuid'`, so an undeclared slot short-circuits into the identical arm.
 *
 * ⚠️ **`idConstraint:` here NARROWS; it does not widen.** The resource's own declaration owns the
 * shape of `{id}` across all of its mounts — an operation that disagreed with its resource about what
 * a `{id}` *is* would be describing a different resource. The slot exists for the case the estate
 * actually has: a resource mounted unconstrained whose one operation wants the tighter match so a
 * sibling literal segment is not swallowed.
 *
 * ⚠️ **The mount option still wins where it is passed, and that is a MIGRATION state, not the design.**
 * The intended end state (ticket 14) is that `op()` stops reading `$options['method']` and `$options['idConstraint']`
 * entirely. It cannot until every call site has moved, and one of them
 * (`laravel-beam-accounts`' `Concerns\WiresDemo`, mounting the imperative `LogInAsUser` as GET) is in a
 * package this landing did not own. Removing the option read early would have silently turned that
 * host's signed login-as link into a POST — a 405 behind a green suite, on a signed URL nobody can
 * re-mint. The precedence is therefore *declaration first, option second, default third*, and the
 * option arm is what gets deleted when the last site moves.
 *
 * ## `delivery:` — what the operation puts on the wire
 *
 * particle-operation-surface 11 and 14. The third scalar-ish slot, and the only one of the three that
 * is NOT a move: nothing anywhere could previously say what an operation delivers. An op's `output:`
 * names a Data class, which answers *what JSON shape comes back* and is silent about the case that
 * needs answering — an operation that returns a PDF, a calendar, a zip, a stream of bytes. Those
 * documented as an untyped 200 with a guessed media type or none at all.
 *
 * The slot takes a {@see DeclaresDelivery} — the same four-method port a
 * {@see ResourceRendering} states its wire facts through — normalised by
 * {@see DeliveryResolvers} in the identical instance / class-string / `null` shape as `subject:`.
 *
 * **Three readers, and the slot is worth nothing without them.** This map's most-repeated defect is *a
 * declaration nothing reads*, recorded eleven times before this landing, so each one is named:
 *
 *   1. {@see ParticleOperationController::format()} — 422s a `?format`
 *      outside the declared enumeration, BEFORE `handle` runs. This is the ENFORCEMENT half, and it is
 *      the clause the now-deleted `RenderingsController` used to own (ticket 13, 11 A6). Without it,
 *      dissolving that controller would have regressed format validation from enforced-and-published to
 *      per-rendering ad hoc.
 *   2. the optional documentation projection +
 *      the optional documentation projection — the PUBLICATION half: one
 *      `content` entry per declared media type at 200, the declared response headers, and the 422 the
 *      enumeration implies. Scribe's own model is one-content-type-per-status and structurally cannot
 *      say this, which is why the pair exists.
 *   3. {@see frameworkParameters()} below, which is what makes `?format` beam's parameter rather than
 *      caller input — see the warning there.
 *
 * ⚠️ **`null` is silence, not a stop, and the direction is deliberate.** An operation declaring no
 * delivery documents and behaves EXACTLY as it did before the slot existed: no `?format`, nothing
 * validated, no 422, the `output:`-derived 200 untouched. Every one of the estate's declarations is in
 * that state today, so anything else would be a behaviour change dressed as an addition. A `delivery:`
 * naming a class that is not the port DOES throw — that is grammar, not a fact about the host.
 *
 * @api
 */
class ParticleOperation implements HasRegistryKey
{
    /**
     * The query parameters Laravel's URL signer appends to a signed route, and therefore the ones an
     * operation that accepts a signed credential receives without any host having declared them.
     *
     * Spelled here rather than read from the framework because Laravel has no public constant for
     * them: `Illuminate\Routing\UrlGenerator::signedRoute()` writes `expires` and
     * `hasValidSignature()` strips `signature`/`expires` before rehashing, both as string literals.
     * A pinned copy with this note is honest; a private-API read would not be.
     *
     * @var list<string>
     */
    public const SIGNATURE_PARAMETERS = ['expires', 'signature'];

    /**
     * The query parameter that selects which representation a `delivery:`-declaring operation returns.
     *
     * Beam's, not the host's: {@see ParticleOperationController::format()} reads and validates it, so no
     * `input:` could declare it and `rejectInput()` would otherwise read it as unexpected caller
     * payload. Spelled once here and consumed through {@see frameworkParameters()}, so the branch that
     * forgives it, the branch that enforces it, and the reference that publishes it cannot disagree
     * about its name — the same coupling `SIGNATURE_PARAMETERS` above buys.
     *
     * The name matches the deleted `RenderingsController`'s `?format` exactly, because three live URLs
     * moved from that controller onto this surface (ticket 13) and a renamed parameter would have broken
     * every one.
     */
    public const FORMAT_PARAMETER = 'format';

    /**
     * @param  string  $resource  the particle resource key this operation hangs off (for the route + auth)
     * @param  string  $name  the operation slug in the URL (`…/{id}/{name}`)
     * @param  OperationKind  $kind  read | write | task | stream — sync-call vs queueable-dispatch vs held-stream
     * @param  Closure  $handle  host code. Task ⇒ returns a `ShouldQueue` job built from
     *                           `($model, $request, $actor)`; Read/Write ⇒ returns a response envelope;
     *                           Stream ⇒ `($model, $request, $actor, Emitter $emit)`, pushes framed events.
     * @param  string|false|null  $ability  the authorization token checked before the op runs
     *                                      (deny-default); `false` declares the op UNGATED deliberately;
     *                                      `null` is undeclared (see the class docblock)
     * @param  class-string|false|null  $abilityModel  the subject the ability is checked against; null ⇒
     *                                                 the resolved instance (a cross-model ability names
     *                                                 its own, e.g. run authorizes `create` on
     *                                                 `Fragment`, not the batch); `false` ⇒ no subject,
     *                                                 the entitlement plane
     * @param  (Closure(mixed): mixed)|null  $respond  a Task's response projector
     *                                                 (given the refreshed model); null ⇒ a bare `{ queued: true|false }`
     * @param  class-string|false|null  $input  the Data class this op ACCEPTS — its declared payload
     *                                          contract; `false` declares it accepts nothing; `null` is
     *                                          undeclared (see the class docblock)
     * @param  class-string|array<string, list<class-string>>|null  $output  the Data class this op RETURNS; on
     *                                                                       a Stream, an event-name → payload-list
     *                                                                       map (see the class docblock)
     * @param  bool  $signed  whether a validly-signed URL is an ADMITTING credential for this op — it
     *                        satisfies `ability:` and makes `expires`/`signature` framework parameters
     *                        rather than caller input (see the class docblock)
     * @param  ResolvesOperationSubject|class-string<ResolvesOperationSubject>|null  $subject  WHAT this
     *                                                                                         operation resolves before `handle` runs. `null` ⇒ {@see RecordSubject},
     *                                                                                         which is what every declaration had implicitly. ⚠️ Spell it
     *                                                                                         `RecordSubject::class` or `new ActorSubject` — a static factory call
     *                                                                                         (`Subject::record()`) is not a constant expression and FATALS inside the
     *                                                                                         `#[ParticleOp]` twin, so the two declaration sites would not be able to
     *                                                                                         say the same thing. See {@see SubjectResolvers}
     * @param  HttpMethod|null  $method  the HTTP verb this operation mounts under; `null` ⇒ POST, which
     *                                   is exactly what {@see ParticleMounter::op()}'s
     *                                   `$options['method'] ?? 'post'` already did (see the class docblock)
     * @param  IdConstraint|null  $idConstraint  a NARROWING override of the resource's `{id}` shape for
     *                                           this operation's mount; `null` ⇒ inherit the mount's own
     *                                           (see the class docblock and {@see IdConstraint})
     * @param  DeclaresDelivery|class-string<DeclaresDelivery>|null  $delivery  WHAT this operation puts
     *                                                                          on the wire — media types, added headers, the applied
     *                                                                          default format, and the format enumeration it accepts.
     *                                                                          `null` ⇒ undeclared, which is byte-identical to today
     *                                                                          (see the class docblock). ⚠️ Spell it
     *                                                                          `MyDelivery::class` or `new MyDelivery` — a static
     *                                                                          factory call is not a constant expression and FATALS
     *                                                                          inside the `#[ParticleOp]` twin. See
     *                                                                          {@see DeliveryResolvers}
     * @param  class-string|null  $model  ⚠️ **DEPRECATED, and last in the signature for that reason**
     *                                    (ticket 18) — declare a `#[ParticleResource]` for `$resource` whose
     *                                    `backing:` names the model, and omit this. It was documented as the
     *                                    fallback subject class for a resource key naming no registered
     *                                    resource, *"live at 13+ sites"*; that counted declaration sites in
     *                                    source, and the booted population across all 21 `~/Herd` roots is
     *                                    **0 of 107 registered operations** (2026-08-31). It is read only
     *                                    when the resource is unregistered or its backing is not a
     *                                    `BacksModel` — see the class docblock
     * @param  string|null  $summary  authored endpoint title; null preserves the derived title fallback
     * @param  string|null  $description  authored endpoint description; null preserves the kind fallback
     * @param  array<int, class-string<Data>>|null  $errors  the body Data this op answers with at each NON-success status
     *                                                       (`[422 => RefusalData::class]`), the body bare as the op
     *                                                       writes it; `null` is undeclared. It parallels `output:` at
     *                                                       the same declaration site (particle-doctrine §The invariant,
     *                                                       site 2), so it is not a fourth site. See the class docblock
     * @param  list<Requires>|null  $requires  the Requirements this op's own declaration attaches to its behavior
     *                                         ({@see key()}; agreements 05, ADR-0247 amendment). `null` declares none
     *                                         and no audit counts the omission. Read through the
     *                                         {@see RequirementDeclarations} port — beam's slot default reports it —
     *                                         so {@see declaredErrors()} implies `errors:428` for it and the
     *                                         controller asks admission for it after the ability check. A
     *                                         Requires' `on:` splits a RESOURCE's verbs and is ignored here
     * @param  bool  $recordsAssent  for a Write operation, declares that its handler records the submitted Agreement
     *                               member through {@see \Splicewire\Beam\Agreements\AssentRecorder}; required when
     *                               an occurrence or creates-its-subject Requirement is attached
     * @param  bool|null  $agent  whether the generic record tools offer this op to agents (ai-maturity-angle 09):
     *                            `true` offers it, `false` is declared not offered, `null` is undeclared and counted
     *                            by {@see \Splicewire\Beam\Doctor\UndeclaredAgentOfferAudit}. `true` must pass
     *                            {@see agentRefusals()}, so a refused declaration fails at registration
     */
    public function __construct(
        public string $resource,
        public string $name,
        public OperationKind $kind,
        public Closure $handle,
        public string|false|null $ability = null,
        public string|false|null $abilityModel = null,
        public ?Closure $respond = null,
        public string|false|null $input = null,
        public string|array|null $output = null,
        public bool $signed = false,
        public ResolvesOperationSubject|string|null $subject = null,
        public ?HttpMethod $method = null,
        public ?IdConstraint $idConstraint = null,
        public DeclaresDelivery|string|null $delivery = null,
        public ?string $model = null,
        public ActionAffordance|string|false|null $affordance = null,
        public ?string $summary = null,
        public ?string $description = null,
        public ?array $errors = null,
        public ?array $requires = null,
        public bool $recordsAssent = false,
        public ?bool $agent = null,
    ) {
        if ($recordsAssent && $kind !== OperationKind::Write) {
            throw new InvalidArgumentException("Particle operation [{$resource}.{$name}] can declare recordsAssent only when its kind is Write.");
        }
        Requires::assertList($requires, "Particle operation [{$resource}.{$name}]");
        foreach ($requires ?? [] as $requirement) {
            if ($requirement->resolver !== null && self::subjectIsAbsent($subject)) {
                throw new InvalidArgumentException(sprintf(
                    'Particle operation [%s.%s] declares subject-aware Requires [%s] but its subject resolver yields no model.',
                    $resource,
                    $name,
                    $requirement->label(),
                ));
            }

            // agreements 16: `on` splits a RESOURCE's verbs; an operation is one behavior, so a create-only binding means
            // nothing here and is refused rather than read as a subject test.
            if ($requirement->bindsOnlyNewRecords()) {
                throw new InvalidArgumentException("Particle operation [{$resource}.{$name}] declares Requires [{$requirement->label()}] on [create]; `on: 'create'` binds a resource's create and is meaningless on an operation.");
            }
        }
        Requires::assertMemberInput($requires, $input, "Particle operation [{$resource}.{$name}]");
        $this->assertOutputMatchesKind();
        $this->assertAffordanceSpelling();
        $this->assertErrorsDeclareRefusals();
        $this->assertAgentAdmission();
    }

    /**
     * The subject resolvers an agent-offered op may declare (ai-maturity-angle 01 Ruling 3). Their coordinates are
     * `['id']` or `[]`, which a tool call can supply. `ParentSubject` reads its parent from an edge's route defaults and
     * a host resolver may read anything, so both wait for their own ticket (Ruling 14).
     *
     * @var list<class-string<ResolvesOperationSubject>>
     */
    public const AGENT_SUBJECTS = [RecordSubject::class, ColumnSubject::class, ActorSubject::class, NoSubject::class];

    /**
     * Why `agent: true` cannot be admitted on this op, one sentence per rule it breaks; empty when it can
     * (ai-maturity-angle 01 Ruling 3). The constructor, the generator's check and
     * {@see \Splicewire\Beam\Doctor\UndeclaredAgentOfferAudit} all read this one list, so they cannot disagree.
     *
     * `signed:` is not a rule: a tool has no signature plane, so it always falls through to `ability:`.
     *
     * @return list<string>
     */
    public function agentRefusals(): array
    {
        $refusals = [];

        if (! is_string($this->ability) || $this->ability === '') {
            $refusals[] = 'it declares no string `ability:`, and an ungated op offered to a model is an open door';
        }
        if ($this->input !== false && ! (is_string($this->input) && is_subclass_of($this->input, Data::class))) {
            $refusals[] = 'its `input:` is not declared as a Data class or `false`';
        }
        if (trim($this->summary ?? '') === '') {
            $refusals[] = 'it declares no `summary:`, which is what the model reads to choose it';
        }
        if ($this->kind === OperationKind::Stream) {
            $refusals[] = 'it is a Stream, and a tool call cannot hold a stream open';
        }
        if (! $this->takesOnlyOperationCall()) {
            $refusals[] = 'its handler does not take exactly one `OperationCall` (a legacy handler reads the Request)';
        }
        if (! in_array($this->subjectResolverClass(), self::AGENT_SUBJECTS, true)) {
            $refusals[] = sprintf('its subject resolver [%s] is not one of %s', $this->subjectResolverClass(), implode(', ', array_map(
                fn (string $class): string => class_basename($class), self::AGENT_SUBJECTS,
            )));
        }

        return $refusals;
    }

    /** Whether the generic record tools offer this op: declared `agent: true` (admitted at registration). */
    public function offeredToAgents(): bool
    {
        return $this->agent === true;
    }

    /** Whether `agent:` was left undeclared — the residue state, not the declared `false`. */
    public function agentUndeclared(): bool
    {
        return $this->agent === null;
    }

    /** The class of this op's subject resolver; an undeclared `subject:` is {@see RecordSubject}. */
    public function subjectResolverClass(): string
    {
        return match (true) {
            $this->subject instanceof ResolvesOperationSubject => $this->subject::class,
            is_string($this->subject) => ltrim($this->subject, '\\'),
            default => RecordSubject::class,
        };
    }

    private function takesOnlyOperationCall(): bool
    {
        try {
            return OperationCall::wantedBy($this->handle)
                && (new \ReflectionFunction($this->handle))->getNumberOfParameters() === 1;
        } catch (\LogicException) {
            return false;
        }
    }

    private function assertAgentAdmission(): void
    {
        if ($this->agent !== true) {
            return;
        }

        $refusals = $this->agentRefusals();

        if ($refusals !== []) {
            throw new InvalidArgumentException(sprintf(
                'Particle operation [%s] declares `agent: true`, which is refused: %s. Fix the declaration, or declare `agent: false`.',
                $this->key(),
                implode('; ', $refusals),
            ));
        }
    }

    private static function subjectIsAbsent(ResolvesOperationSubject|string|null $subject): bool
    {
        if ($subject instanceof ResolvesOperationSubject) {
            return ! $subject->yieldsSubject();
        }

        return is_string($subject) && is_a($subject, NoSubject::class, true);
    }

    /**
     * `errors:` declares what an op answers when it REFUSES (music-capability-lift 34/35): a non-success status mapped to the
     * Data class written as the whole body at that status, e.g. a bare `422` naming the refusal's code. It is the refusal
     * twin of `output:`, at the same declaration site (particle-doctrine §The invariant, site 2): the spec documents each
     * declared status from it and the generated clients hydrate a typed refusal from it, instead of every caller parsing the
     * body by hand. Requirement admission reads the 428 slot to build its refusal response; other
     * refusal responses remain the operation's responsibility.
     *
     * A success or non-HTTP status, or a body that is not a Data class, is a declaration the author could have spelled
     * right, so it fails here at registration rather than generating a wrong client.
     */
    private function assertErrorsDeclareRefusals(): void
    {
        foreach ($this->errors ?? [] as $status => $class) {
            if (! is_int($status) || $status < 400 || $status > 599) {
                throw new InvalidArgumentException("Particle operation [{$this->key()}] declares `errors:` at status [{$status}]; "
                    .'the slot maps a 4xx or 5xx status to its body Data. A success body is `output:`.');
            }
            if (! is_string($class) || ! is_subclass_of($class, Data::class)) {
                throw new InvalidArgumentException(sprintf(
                    'Particle operation [%s] declares `errors:` [%d] => [%s], which is not a %s class.',
                    $this->key(), $status, is_string($class) ? $class : get_debug_type($class), Data::class,
                ));
            }
        }
    }

    /**
     * `affordance:` is THREE-state, like `input:` and `ability:` (particle-operation-surface 21, ADR-0223):
     *
     *   - an {@see ActionAffordance} (or the shorthand `'action'`) — frame draws this op as an action on its
     *     resource's framed screen;
     *   - **`false`** — declared NOT to be drawn. A decision: the op is API-only, or its screen is the host's;
     *   - **`null`** — undeclared. Nothing is drawn, exactly as before the slot existed, and
     *     {@see UndeclaredAffordanceAudit} counts it on a Write so the omission stays
     *     visible until someone decides.
     *
     * The only string the slot accepts is the shorthand; anything else is a declaration the author could have
     * spelled right, so it fails at registration rather than rendering nothing.
     */
    private function assertAffordanceSpelling(): void
    {
        if (is_string($this->affordance) && $this->affordance !== ActionAffordance::Shorthand) {
            throw new InvalidArgumentException(sprintf(
                "Particle operation [%s] declares `affordance: '%s'`. The slot takes `'%s'`, a `new %s(...)`, "
                .'`false` (declared not drawn) or nothing (undeclared).',
                $this->key(),
                $this->affordance,
                ActionAffordance::Shorthand,
                ActionAffordance::class,
            ));
        }
    }

    /**
     * The declared action affordance, with the shorthand expanded — null for both `false` and undeclared,
     * which the caller distinguishes through `$affordance` itself when it needs to (the audit does).
     */
    public function actionAffordance(): ?ActionAffordance
    {
        return match (true) {
            $this->affordance instanceof ActionAffordance => $this->affordance,
            $this->affordance === ActionAffordance::Shorthand => new ActionAffordance,
            default => null,
        };
    }

    /** Whether `affordance:` was left undeclared — the residue state, not the declared `false`. */
    public function affordanceUndeclared(): bool
    {
        return $this->affordance === null;
    }

    /**
     * A Stream's `output` is an event-name map and every other kind's is a single class — the two are not
     * interchangeable, so a mismatch is a declaration bug and fails at registration rather than silently
     * generating the wrong client type.
     *
     * This runs in the constructor deliberately: attribute discovery and manual `register()` both build this
     * object, so validating here is the one place that catches both paths.
     */
    private function assertOutputMatchesKind(): void
    {
        if ($this->output === null) {
            return;
        }

        $isStream = $this->kind === OperationKind::Stream;

        if ($isStream && ! is_array($this->output)) {
            throw new InvalidArgumentException(
                "Particle operation [{$this->key()}] is a Stream, so its `output:` must be an event-name map "
                .'of `[eventName => [DataClass, ...]]` — a stream emits discrete typed events under distinct '
                .'wire names, not one resolved payload.'
            );
        }

        if (! $isStream && is_array($this->output)) {
            throw new InvalidArgumentException(
                "Particle operation [{$this->key()}] is a {$this->kind->name}, so its `output:` must be a "
                .'single Data class-string. An event-name map is only meaningful on a Stream.'
            );
        }
    }

    /**
     * The operation's own address, root-free — `{resource}.{name}`.
     *
     * Root-free on purpose: {@see ParticleOperationRegistry} stamps `beam.particle.operations` on the
     * way in ({@see BasicRegistry::door()}), and an entry that spelled the
     * root would be re-keyed at every declaration site the day the root moves. "You cannot register
     * outside your own root because you never spell the root."
     */
    public function registryKey(): RegistryKey
    {
        return Key::parse($this->key());
    }

    /**
     * The same address as a plain string — kept because it is what error messages interpolate and what
     * the mount stamps onto the route.
     */
    public function key(): string
    {
        return "{$this->resource}.{$this->name}";
    }

    /**
     * The refusals this op answers with, as every READER sees them: the author's `errors:` plus, when the host has
     * attached a Requirement to this behavior ({@see RequirementDeclarations::declares()}) — or this op's own
     * `requires:` slot carries one, which beam's slot default reports through the same port (agreements 05) — an implied
     * `428 => RequirementRefusalData::class` (agreements 04, ADR-0247 amendment).
     *
     * `$errors` stays the author's declaration, untouched. An author's own 428 is never replaced: a different class
     * there is the conflict {@see RequirementRefusalDeclaredAudit} fails and the controller's guard throws on. Under
     * {@see \Splicewire\Beam\Agreements\NullRequirementDeclarations} this returns `$errors` itself, so a host without the
     * seam reads exactly what it read before.
     *
     * @return array<int, class-string<Data>>|null
     */
    public function declaredErrors(): ?array
    {
        if (isset($this->errors[428])
            || ! app()->bound(RequirementDeclarations::class)
            || ! app(RequirementDeclarations::class)->declares($this->key())) {
            return $this->errors;
        }

        return ($this->errors ?? []) + [428 => RequirementRefusalData::class];
    }

    /**
     * The permission name this operation would be gated on if it declared nothing.
     *
     * It is {@see Key()}, unchanged — that is the whole finding, not a coincidence to be papered over
     * with a mapping table. `PermissionNamer::assemble('market-products', 'approve')` produces
     * `market-products.approve`; the registry key minus the stamped root is `market-products.approve`.
     * The two vocabularies already agreed; the `:` separator was the only thing that hid it.
     *
     * ⚠️ **Measured, and it is 20 of 21 rather than 21 of 21.** `PermissionNamer::assemble()` runs
     * `Str::slug()` over each part, so a resource key spelled with underscores diverges: live in the
     * flagship app, `fragment_url_batch` + `run` derives `fragment_url_batch.run` here and
     * `fragment-url-batch.run` there. That is one resource key estate-wide, and it is the one that is
     * not in the house spelling — {@see Key}'s own docblock states dotted-kebab is the spelling for
     * anything newly written and that `_`/`:` exist only so a domain that ALREADY spells its identity
     * that way is not forced through a rename. So the divergence is not repaired by slugging here (that
     * would make the key and the permission name two different strings, which is the thing this method
     * exists to deny); it is repaired by spelling the resource key in kebab. Recorded rather than
     * papered over, because it will bite exactly once — the day someone gives that op a permission.
     *
     * ⚠️ Not yet consulted by {@see ParticleOperationController} — see the class docblock for the
     * flip's schedule and why it is staged rather than landed.
     */
    public function permissionName(): string
    {
        return $this->key();
    }

    /**
     * Whether this operation's authorization is UNDECLARED — the residue state, and the one the flip
     * closes. `false` (deliberately ungated) is a declaration and answers `false` here.
     */
    public function gateUndeclared(): bool
    {
        return $this->ability === null;
    }

    /**
     * The parameters the FRAMEWORK accepts on THIS operation, as opposed to the ones the host declares
     * through `input:`.
     *
     * Three sources, and all three are properties of the operation rather than of any one of them:
     * {@see OperationKind::frameworkParameters()} contributes the kind's (a Task's `?async`), `signed:`
     * contributes {@see SIGNATURE_PARAMETERS}, and `delivery:` contributes {@see FORMAT_PARAMETER} when
     * it enumerates a format axis. The union lives here rather than on the enum because the enum cannot
     * see a declaration — which is exactly how the signed-link defect resurfaced through `input:`
     * (ticket 95): `rejectInput()` asked
     * the KIND what the framework accepts, the kind had no way to know the mount was signed, and
     * `expires`/`signature` came back as caller input.
     *
     * ⚠️ **`format` is here for that same reason, and it was found by looking rather than by being
     * bitten.** `?format` is beam's parameter — the controller reads and validates it, no host `input:`
     * declares it — so an operation declaring `input: false` alongside a format axis would have had
     * every `?format=…` request 422'd by `rejectInput()` as unexpected caller payload. That is ticket
     * 95's bite exactly, one slot over, and `media.download` (`input: false`) is the shape it would
     * have landed on had its delivery enumerated formats.
     *
     * Read by {@see ParticleOperationController::rejectInput()} (what `input: false` forgives) and by
     * `ParticleOperationParameterStrategy` (what the reference publishes), so the branch that enforces
     * and the document that describes cannot disagree.
     *
     * @return list<string>
     */
    public function frameworkParameters(): array
    {
        return [
            ...$this->kind->frameworkParameters(),
            ...($this->signed ? self::SIGNATURE_PARAMETERS : []),
            ...($this->formats() === [] ? [] : [self::FORMAT_PARAMETER]),
        ];
    }

    /**
     * The representations this operation accepts on `?format`, off its declared `delivery:`.
     *
     * Empty for an operation that declares no delivery AND for one whose delivery states no format
     * axis — the two are the same on the wire (nothing is validated, nothing is published) and
     * deliberately not distinguished here. {@see DeclaresDelivery::formats()} carries why an empty list
     * is a stronger statement than a one-member one.
     *
     * @return list<string>
     */
    public function formats(): array
    {
        return DeliveryResolvers::contract($this)['formats'] ?? [];
    }
}
