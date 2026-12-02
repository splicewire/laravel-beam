<?php

namespace Splicewire\Beam\Tests\Frame;

use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Rushing\DataFilters\Facades\DataFilter;
use Rushing\DataFilters\Registry\ResourceDefinition as FilterDefinition;
use Schemastud\Frame\Contracts\ResourceAccessGate;
use Schemastud\Frame\FrameServiceProvider;
use Schemastud\Frame\Registry\FormMode;
use Schemastud\Frame\Registry\NavMetadata;
use Schemastud\Frame\Registry\ResourceDefinition;
use Splicewire\Beam\Authorization\AuthenticatedReadPolicy;
use Splicewire\Beam\Authorization\ResourceReadGuard;
use Splicewire\Beam\Authorization\ResourceVisibility;
use Splicewire\Beam\Facades\Particle;
use Splicewire\Beam\Particle\Backing\ResourceBacking;
use Splicewire\Beam\Particle\ParticleResource;
use Splicewire\Beam\Particle\ParticleResourceRegistry;
use Splicewire\Beam\Particle\ScopedIndexQuery;
use Splicewire\Beam\Realm\RealmEntitlementResourceGate;
use Splicewire\Beam\Tests\Fixtures\ReadGuard\BareGadgetQuery;
use Splicewire\Beam\Tests\Fixtures\ReadGuard\Gadget;
use Splicewire\Beam\Tests\Fixtures\ReadGuard\GadgetData;
use Splicewire\Beam\Tests\Fixtures\ReadGuard\GadgetParentScope;
use Splicewire\Beam\Tests\Fixtures\ReadGuard\OwnedGadgetQuery;
use Splicewire\Beam\Tests\TestCase;

class UngatedResourceReadTest extends TestCase
{
    private array $projected = [];

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), FrameServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', str_repeat('g', 32));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $app['config']->set('auth.providers.users.model', FrameReadActor::class);
        $app['config']->set('frame.middleware', ['web', 'auth']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame('', DB::selectOne('PRAGMA database_list')->file);
        $this->assertInstanceOf(RealmEntitlementResourceGate::class, app(ResourceAccessGate::class));

        Schema::create('frame_read_actors', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('gadgets', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
        });

        $actor = FrameReadActor::create(['name' => 'Ada']);
        $foreign = FrameReadActor::create(['name' => 'Bo']);
        Gadget::create(['user_id' => $actor->getKey()]);
        Gadget::create(['user_id' => $foreign->getKey()]);
        $this->actingAs($actor);
    }

    private function declare(string $key = 'gadgets', ?Closure $scope = null, ?string $readPolicy = null): void
    {
        app(ParticleResourceRegistry::class)->register(new ParticleResource(
            key: $key,
            backing: Gadget::class,
            data: GadgetData::class,
            scope: $scope,
            readPolicy: $readPolicy,
            project: function (Gadget $gadget): GadgetData {
                $this->projected[] = $gadget->getKey();

                return new GadgetData((string) $gadget->getKey());
            },
            readOnly: true,
            label: 'Gadgets',
        ));
    }

    public function test_canonical_list_refuses_the_same_ungated_population_as_particle_index(): void
    {
        $this->declare();
        Particle::mount('gadgets')->only(['index'])->register();

        $this->getJson('/gadgets')->assertForbidden();
        $this->getJson('/frame/resources/gadgets')->assertForbidden();
        $this->assertSame([], $this->projected);
    }

    public function test_known_record_id_cannot_replace_a_declared_read_boundary(): void
    {
        $this->declare();

        $this->getJson('/frame/resources/gadgets/records/2')->assertForbidden();
        $this->assertSame([], $this->projected);
    }

    public function test_summary_refuses_the_ungated_population_before_aggregation(): void
    {
        $this->declare();
        DB::enableQueryLog();
        DB::flushQueryLog();

        $this->getJson('/frame/resources/gadgets/summary')->assertForbidden();
        $queries = array_column(DB::getQueryLog(), 'query');
        $this->assertSame([], array_values(array_filter($queries, fn (string $query): bool => str_contains(strtolower($query), 'count('))));
    }

    public function test_authenticated_authority_and_owner_scope_serve_list_detail_and_summary(): void
    {
        $this->declare(
            scope: fn ($query) => $query->where('user_id', request()->user()->getAuthIdentifier()),
            readPolicy: AuthenticatedReadPolicy::class,
        );

        $this->getJson('/frame/resources/gadgets')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', '1');
        $this->getJson('/frame/resources/gadgets/records/1')->assertOk()->assertJsonPath('data.id', '1');
        $this->getJson('/frame/resources/gadgets/records/2')->assertNotFound();
        $this->getJson('/frame/resources/gadgets/summary')->assertOk()->assertJsonPath('figures.0.value', 1);
        $this->assertSame([1, 1], $this->projected);
    }

    public function test_user_query_controls_do_not_authorize_a_bare_resource(): void
    {
        $this->declare();

        $this->getJson('/frame/resources/gadgets?filter[user_id]=1')->assertForbidden();
        $this->getJson('/frame/resources/gadgets/summary?filter[user_id]=1')->assertForbidden();
    }

    public function test_authenticated_authority_and_a_predicated_query_preserve_the_owned_list_and_aggregate(): void
    {
        $this->declare(readPolicy: AuthenticatedReadPolicy::class);
        DataFilter::registry()->registerDefinition(new FilterDefinition('gadgets', GadgetData::class, OwnedGadgetQuery::class, Gadget::class));

        $this->getJson('/frame/resources/gadgets')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', '1');
        $this->getJson('/frame/resources/gadgets/summary')->assertOk()->assertJsonPath('figures.0.value', 1);
    }

    public function test_a_gate_before_superuser_can_read_the_otherwise_ungated_population(): void
    {
        $this->declare();
        Gate::before(fn () => true);

        $this->getJson('/frame/resources/gadgets')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/frame/resources/gadgets/records/2')->assertOk()->assertJsonPath('data.id', '2');
        $this->getJson('/frame/resources/gadgets/summary')->assertOk()->assertJsonPath('figures.0.value', 2);
    }

    /**
     * A hard realm entitlement is a read authorization. 473fbfd (2026-09-22) applied the ungated-read
     * rule to the Frame socket and named three authorizers (a policy, tenancy, a predicate), so every
     * policy-less resource an operator realm fences refused its own entitled operators: 9 of 27 operator
     * resources on tower, teams and tenants included (ux-demo replay, 2026-09-23). The realm gate already
     * refuses everyone else at the socket, so a caller who passes it has been authorized for exactly
     * this population.
     */
    public function test_an_entitled_holder_of_a_gated_realm_reads_its_policy_less_resource(): void
    {
        config(['beam.core.realm_gates' => ['staffroom' => ['entitlement' => 'staff.read']]]);
        app(ParticleResourceRegistry::class)->loadRealmMap(['staffroom' => ['gadgets']]);
        Gate::define('entitlement:staff.read', fn () => true);
        $this->declare();

        $this->getJson('/frame/resources/gadgets')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/frame/resources/gadgets/records/2')->assertOk()->assertJsonPath('data.id', '2');
    }

    public function test_a_caller_without_the_realm_entitlement_is_still_refused(): void
    {
        config(['beam.core.realm_gates' => ['staffroom' => ['entitlement' => 'staff.read']]]);
        app(ParticleResourceRegistry::class)->loadRealmMap(['staffroom' => ['gadgets']]);
        Gate::define('entitlement:staff.read', fn () => false);
        $this->declare();

        $this->getJson('/frame/resources/gadgets')->assertForbidden();
    }

    public function test_membership_of_an_ungated_realm_does_not_authorize_a_bare_read(): void
    {
        config(['beam.core.realm_gates' => []]);
        app(ParticleResourceRegistry::class)->loadRealmMap(['lobby' => ['gadgets']]);
        $this->declare();

        $this->getJson('/frame/resources/gadgets')->assertForbidden();
    }

    /**
     * A row scope narrows the population an entitlement authorizes; it never cancels the entitlement. 01abf93 made a
     * declared scope stop authenticating an ungated read, but returned before the realm entitlement was asked, so a
     * scoped twin of `tenants` refused the operators who read the whole table (launch ticket 00, 2026-10-16:
     * laravel-beam-tenancy's TenantsSummaryIndexParityTest and TenantsSummaryProviderTest).
     */
    public function test_an_entitled_holder_of_a_gated_realm_reads_its_scoped_resource_through_the_scope(): void
    {
        config(['beam.core.realm_gates' => ['staffroom' => ['entitlement' => 'staff.read']]]);
        app(ParticleResourceRegistry::class)->loadRealmMap(['staffroom' => ['gadgets']]);
        Gate::define('entitlement:staff.read', fn () => true);
        $this->declare(scope: fn ($query) => $query->where('user_id', 2));

        $this->getJson('/frame/resources/gadgets')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', '2');
        $this->getJson('/frame/resources/gadgets/summary')->assertOk()->assertJsonPath('figures.0.value', 1);
        $this->getJson('/frame/resources/gadgets/records/1')->assertNotFound();
    }

    public function test_a_scoped_resource_still_refuses_a_caller_without_the_realm_entitlement(): void
    {
        config(['beam.core.realm_gates' => ['staffroom' => ['entitlement' => 'staff.read']]]);
        app(ParticleResourceRegistry::class)->loadRealmMap(['staffroom' => ['gadgets']]);
        Gate::define('entitlement:staff.read', fn () => false);
        $this->declare(scope: fn ($query) => $query->where('user_id', 2));

        $this->getJson('/frame/resources/gadgets')->assertForbidden();
        $this->getJson('/frame/resources/gadgets/summary')->assertForbidden();
    }

    public function test_a_scoped_resource_in_an_ungated_realm_is_still_refused(): void
    {
        config(['beam.core.realm_gates' => []]);
        app(ParticleResourceRegistry::class)->loadRealmMap(['lobby' => ['gadgets']]);
        $this->declare(scope: fn ($query) => $query->where('user_id', 2));

        $this->getJson('/frame/resources/gadgets')->assertForbidden();
    }

    /**
     * A surface must not offer what the read boundary refuses: `listable()` asks this guard for a
     * policy-less model-backed resource, for the NAMED actor — the ambient user here is entitled, and a
     * guest asked about in the same request is still refused.
     */
    public function test_listing_a_policy_less_resource_follows_the_read_boundary_for_the_named_actor(): void
    {
        $this->declare();
        $definition = app(ParticleResourceRegistry::class)->get('gadgets')->toResourceDefinition();
        $visibility = app(ResourceVisibility::class);

        $this->assertFalse($visibility->listable($definition, auth()->user()));

        config(['beam.core.realm_gates' => ['staffroom' => ['entitlement' => 'staff.read']]]);
        app(ParticleResourceRegistry::class)->loadRealmMap(['staffroom' => ['gadgets']]);
        Gate::define('entitlement:staff.read', fn ($user) => $user !== null);

        $this->assertTrue($visibility->listable($definition, auth()->user()));
        $this->assertFalse($visibility->listable($definition, null));
    }

    public function test_frame_manifest_only_advertises_resources_the_actor_can_list(): void
    {
        $this->declare('refused-gadgets');
        $this->declare(
            'admitted-gadgets',
            fn ($query) => $query->where('user_id', request()->user()->getAuthIdentifier()),
            AuthenticatedReadPolicy::class,
        );

        $keys = collect($this->getJson('/frame/manifest')->assertOk()->json('resources'))->pluck('key');

        $this->assertNotContains('refused-gadgets', $keys);
        $this->assertContains('admitted-gadgets', $keys);
    }

    public function test_a_relative_list_with_a_valid_variant_keeps_its_parent_intersection(): void
    {
        $this->declare();
        DataFilter::registry()->registerDefinition(new FilterDefinition('gadgets', GadgetData::class, BareGadgetQuery::class, Gadget::class));
        DataFilter::registry()->registerDefinition(new FilterDefinition('gadgets-variant', GadgetData::class, BareGadgetQuery::class, Gadget::class, 'gadgets'));
        Particle::relative('parents', Gadget::class, via: GadgetParentScope::class, routes: function (): void {
            Particle::mount('gadgets')->only(['index'])->register();
        });

        $this->getJson('/parents/1/gadgets?filterVariant=gadgets-variant')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', '1');
    }

    public function test_a_pure_frame_list_definition_does_not_acquire_beam_authority(): void
    {
        $definition = new ResourceDefinition(
            key: 'pure-frame-gadgets', model: Gadget::class, data: GadgetData::class,
            creatable: false, query: null, editData: null, policy: null, form: FormMode::Bare,
            nav: new NavMetadata('Gadgets'), deletable: false, editable: false,
        );
        $this->assertFalse(app(ParticleResourceRegistry::class)->has($definition->key));
        $this->assertFalse(Gate::allows('viewAny', Gadget::class));

        $this->assertSame(2, app(ScopedIndexQuery::class)->forDefinition($definition)->count());
    }

    /**
     * Inverted by launch security row 51a71469. This used to pin "policy presence is not a second permission check": the
     * guard passed a bound policy on the premise that the policy was asked elsewhere. Measured on 2026-10-05, nothing on
     * the list path asked it, so a refusing policy refused the nav seat and served the rows. A bound policy that DEFINES
     * viewAny is now the list's check.
     */
    public function test_a_bound_policy_whose_view_any_refuses_refuses_the_list(): void
    {
        $this->declare();
        Gate::policy(Gadget::class, RefusingFrameGadgetPolicy::class);
        $this->assertFalse(Gate::allows('viewAny', Gadget::class));

        $this->assertFalse(ResourceReadGuard::forApp()->inspectRead(app(ParticleResourceRegistry::class)->get('gadgets'), request())->allowed());
    }

    /**
     * Inverted by the follow-on to launch security row 51a71469 (build.qa). This used to pin the read ALLOWING when the
     * authorization bases could not be built, so the real query would throw the real error rather than a 403 hiding it.
     * That made a broken boundary fail OPEN. The read now fails closed, asking viewAny (here: no policy, so refused), and
     * the throw is REPORTED, so the real failure is still not hidden. The doctor keeps reading the null as "unread".
     */
    public function test_an_indeterminate_probe_is_reported_and_refuses_rather_than_failing_open(): void
    {
        Exceptions::fake();
        $this->declare(scope: fn () => throw new RuntimeException('Unavailable domain context'));
        $resource = app(ParticleResourceRegistry::class)->get('gadgets');
        $this->assertNull(ResourceReadGuard::forApp()->scoped($resource, request()));
        // ADR-0230: pass the SIGNED-IN actor (setUp actingAs) explicitly — request()->user() is null on this
        // direct call, and the guest rule would short-circuit before the indeterminate scope probe runs. For
        // the authenticated reader the guard still builds the scope, which throws, so the throw is REPORTED
        // and the read still fails closed (viewAny with no policy) — the behaviour this test pins.
        $this->assertFalse(ResourceReadGuard::forApp()->inspectReadFor($resource, request(), auth()->user())->allowed());
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'Unavailable domain context');
    }

    public function test_a_model_less_backing_uses_its_declared_read_policy_without_a_model_policy(): void
    {
        $resource = new ParticleResource(
            key: 'external', backing: new FrameReadExternalBacking, data: GadgetData::class,
            readPolicy: AuthenticatedReadPolicy::class, readOnly: true,
        );

        $this->assertNull(ResourceReadGuard::forApp()->policyBound($resource));
        $this->assertTrue(ResourceReadGuard::forApp()->inspectReadFor($resource, request(), auth()->user())->allowed());
    }
}

class FrameReadActor extends User
{
    protected $table = 'frame_read_actors';

    protected $guarded = [];

    public $timestamps = false;
}

class RefusingFrameGadgetPolicy
{
    public function viewAny(mixed $user): bool
    {
        return false;
    }
}

class FrameReadExternalBacking implements ResourceBacking {}
