<?php

namespace Splicewire\Beam\Tests\Frame;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Schemastud\Frame\FrameServiceProvider;
use Splicewire\Beam\Data\BeamData;
use Splicewire\Beam\Facades\Particle;
use Splicewire\Beam\Particle\ParticleResource;
use Splicewire\Beam\Particle\ParticleResourceRegistry;
use Splicewire\Beam\Realm\RealmResourceOverride;
use Splicewire\Beam\Realm\RealmResourceRegistry;
use Splicewire\Beam\Tests\TestCase;

/**
 * particle-graphql-projection 02, latent item 3 (L3): the realm overlay on the write path.
 *
 * A realm overlay closes a resource's writes for one realm, and the manifest projection Frame's editor reads for that
 * realm says so. Frame CRUD now honours it, narrow-only: a write needs the base declaration AND the realm-bound
 * definition, so an overlay can close a gate but never open one. Both refusals are 405 ActionNotSupported.
 *
 * REST mounts its write verbs from the base declaration when the routes register (ParticleMounter::declaredVerbs()),
 * before any realm is known, and serves them off the base declaration. It is measured here, not changed: a widening
 * overlay cannot open a REST write that the declaration refuses, and a closing overlay does not close one REST serves.
 */
class RealmOverlayCrudProbeTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), FrameServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:']);
        $app['config']->set('frame.middleware', []);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('overlay_probe_records', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Gate::before(fn () => true);
        $this->actingAs(new User);

        $registry = app(ParticleResourceRegistry::class);
        // Writable on its declaration; the tenant overlay closes it.
        $registry->register(new ParticleResource(
            key: 'overlay-probe-records',
            backing: OverlayProbeRecord::class,
            data: OverlayProbeData::class,
            input: OverlayProbeData::class,
            label: 'Overlay probe records',
        ));
        // Read-only on its declaration; the tenant overlay tries to open it.
        $registry->register(new ParticleResource(
            key: 'overlay-widen-records',
            backing: OverlayProbeRecord::class,
            data: OverlayProbeData::class,
            input: OverlayProbeData::class,
            label: 'Overlay widen records',
            readOnly: true,
        ));
        // A mounted realm admits only its members (RealmEntitlementResourceGate::allowsResource()).
        $registry->loadRealmMap(['tenant' => ['overlay-probe-records', 'overlay-widen-records']]);
        app(RealmResourceRegistry::class)->override(
            'overlay-probe-records', 'tenant', new RealmResourceOverride(readOnly: true),
        );
        app(RealmResourceRegistry::class)->override(
            'overlay-widen-records', 'tenant', new RealmResourceOverride(readOnly: false),
        );

        // The host mounts Frame's socket inside its realm boundary; the realm rides the route default
        // that FrameResourceController::forActor() and ParticleListQuery::scoped() both read.
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'frame/resources')) {
                $route->defaults('realm', 'tenant');
            }
        }
    }

    public function test_the_tenant_projection_closes_writes(): void
    {
        $definition = app(ParticleResourceRegistry::class)->definition('overlay-probe-records', 'tenant');

        $this->assertFalse($definition->creatable);
        $this->assertFalse($definition->editable);
        $this->assertFalse($definition->deletable);
    }

    public function test_the_tenant_projection_of_the_widening_overlay_opens_writes(): void
    {
        // The projection widens: that is what Frame must not follow.
        $definition = app(ParticleResourceRegistry::class)->definition('overlay-widen-records', 'tenant');

        $this->assertTrue($definition->creatable);
        $this->assertTrue($definition->editable);
        $this->assertTrue($definition->deletable);
    }

    public function test_frame_crud_honours_a_closing_overlay(): void
    {
        $record = OverlayProbeRecord::create(['name' => 'Before']);
        $path = '/frame/resources/overlay-probe-records';

        $store = $this->postJson($path, ['name' => 'New']);
        $update = $this->putJson($path.'/records/'.$record->id, ['name' => 'After']);
        $destroy = $this->deleteJson($path.'/records/'.$record->id);

        // Was 200/200/204 on 293a124, when FrameResourceController::definition() read the realm-less projection.
        $this->assertSame(
            ['store' => 405, 'update' => 405, 'destroy' => 405],
            ['store' => $store->status(), 'update' => $update->status(), 'destroy' => $destroy->status()],
        );
        $store->assertJsonPath('code', 'action_not_supported');
        $this->assertSame('Before', $record->fresh()->name);
        $this->assertSame(1, OverlayProbeRecord::query()->count());
    }

    public function test_frame_crud_refuses_a_widening_overlay(): void
    {
        $record = OverlayProbeRecord::create(['name' => 'Before']);
        $path = '/frame/resources/overlay-widen-records';

        $store = $this->postJson($path, ['name' => 'New'])->status();
        $update = $this->putJson($path.'/records/'.$record->id, ['name' => 'After'])->status();
        $destroy = $this->deleteJson($path.'/records/'.$record->id)->status();

        $this->assertSame(
            ['store' => 405, 'update' => 405, 'destroy' => 405],
            compact('store', 'update', 'destroy'),
        );
        $this->assertSame('Before', $record->fresh()->name);
    }

    public function test_frame_crud_without_a_realm_follows_the_declaration(): void
    {
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'frame/resources')) {
                unset($route->defaults['realm']);
            }
        }
        $record = OverlayProbeRecord::create(['name' => 'Before']);

        $this->postJson('/frame/resources/overlay-probe-records', ['name' => 'New'])->assertOk();
        $this->postJson('/frame/resources/overlay-widen-records', ['name' => 'New'])->assertStatus(405);
        $this->deleteJson('/frame/resources/overlay-probe-records/records/'.$record->id)->assertNoContent();
    }

    public function test_rest_writes_follow_the_declaration_under_a_realm(): void
    {
        // REST computes its write verbs from the base declaration at mount time and serves the base declaration.
        Route::prefix('rest/{realm}')->group(function (): void {
            Particle::mount('overlay-probe-records', 'overlay-probe-records')->register();
            Particle::mount('overlay-widen-records', 'overlay-widen-records')->register();
        });
        Route::getRoutes()->refreshNameLookups();
        $record = OverlayProbeRecord::create(['name' => 'Before']);

        // The widening overlay opens nothing: the declaration mounted no write route.
        $widen = [
            'store' => $this->postJson('/rest/tenant/overlay-widen-records', ['name' => 'New'])->status(),
            'update' => $this->putJson('/rest/tenant/overlay-widen-records/'.$record->id, ['name' => 'After'])->status(),
            'destroy' => $this->deleteJson('/rest/tenant/overlay-widen-records/'.$record->id)->status(),
        ];
        $this->assertSame(['store' => 405, 'update' => 405, 'destroy' => 405], $widen);
        $this->assertSame('Before', $record->fresh()->name);

        // Recorded 2026-12-02: the closing overlay does not close REST, which never reads an overlay. Named in READY
        // as the remaining REST/Frame difference; root ruled REST is gated only if it honours a widening overlay.
        $store = $this->postJson('/rest/tenant/overlay-probe-records', ['name' => 'New'])->status();
        $this->assertContains($store, [200, 201]);
    }
}

class OverlayProbeRecord extends Model
{
    protected $table = 'overlay_probe_records';

    protected $guarded = [];

    public $timestamps = false;
}

class OverlayProbeData extends BeamData
{
    public function __construct(public string $name) {}
}
