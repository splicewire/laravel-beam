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
use Splicewire\Beam\Particle\ParticleResource;
use Splicewire\Beam\Particle\ParticleResourceRegistry;
use Splicewire\Beam\Realm\RealmResourceOverride;
use Splicewire\Beam\Realm\RealmResourceRegistry;
use Splicewire\Beam\Tests\TestCase;

/**
 * particle-graphql-projection 02, latent item 3: "the realm overlay is inert on the Frame CRUD path".
 *
 * A realm overlay closes a resource's writes for one realm. The manifest projection Frame's editor reads for that
 * realm says so; this probe makes the real Frame requests on routes that carry that realm and records whether the
 * API honours the overlay too.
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

        app(ParticleResourceRegistry::class)->register(new ParticleResource(
            key: 'overlay-probe-records',
            backing: OverlayProbeRecord::class,
            data: OverlayProbeData::class,
            input: OverlayProbeData::class,
            label: 'Overlay probe records',
        ));
        // A mounted realm admits only its members (RealmEntitlementResourceGate::allowsResource()).
        app(ParticleResourceRegistry::class)->loadRealmMap(['tenant' => ['overlay-probe-records']]);
        app(RealmResourceRegistry::class)->override(
            'overlay-probe-records', 'tenant', new RealmResourceOverride(readOnly: true),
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

    public function test_frame_crud_under_the_tenant_realm_today(): void
    {
        $record = OverlayProbeRecord::create(['name' => 'Before']);
        $path = '/frame/resources/overlay-probe-records';

        $store = $this->postJson($path, ['name' => 'New'])->status();
        $update = $this->putJson($path.'/records/'.$record->id, ['name' => 'After'])->status();
        $destroy = $this->deleteJson($path.'/records/'.$record->id)->status();

        // Recorded 2026-12-02 on 293a124: the editor's projection closes all three; the API answers them.
        // FrameResourceController::definition() reads the realm-less projection, so assertWritable() never sees
        // the overlay. An open row on the owner's question, not repaired here; a repair turns this red by design.
        $this->assertSame(
            ['store' => 200, 'update' => 200, 'destroy' => 204],
            compact('store', 'update', 'destroy'),
        );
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
