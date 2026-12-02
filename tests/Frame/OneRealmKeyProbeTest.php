<?php

namespace Splicewire\Beam\Tests\Frame;

use Illuminate\Database\Eloquent\Builder;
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
 * particle-graphql-projection 02 L5: one realm key.
 *
 * A REST mount gets its realm one of two ways: the host stamps the route's `realm` default at its realm boundary, or
 * the mount says `inRealm()`. Both must mean the same thing to every reader: the list scope, the record lookup, the
 * write gate and the ability guard. The probe mounts one resource both ways and compares what a caller sees.
 */
class OneRealmKeyProbeTest extends TestCase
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
        Schema::create('realm_key_probe_records', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Gate::before(fn () => true);
        $this->actingAs(new User);

        $registry = app(ParticleResourceRegistry::class);
        // Its scope narrows to tenant rows only when it is handed the tenant realm.
        $registry->register(new ParticleResource(
            key: 'realm-key-scoped-records',
            backing: RealmKeyProbeRecord::class,
            data: RealmKeyProbeData::class,
            input: RealmKeyProbeData::class,
            label: 'Realm key scoped records',
            scope: fn (Builder $query, ?string $realm = null): Builder => $realm === 'tenant'
                ? $query->where('name', 'like', 'tenant%')
                : $query,
        ));
        // Writable on its declaration; the tenant overlay closes it.
        $registry->register(new ParticleResource(
            key: 'realm-key-closed-records',
            backing: RealmKeyProbeRecord::class,
            data: RealmKeyProbeData::class,
            input: RealmKeyProbeData::class,
            label: 'Realm key closed records',
        ));
        // Read-only on its declaration; the host opens create with only(), and the tenant overlay closes it again.
        $registry->register(new ParticleResource(
            key: 'realm-key-granted-records',
            backing: RealmKeyProbeRecord::class,
            data: RealmKeyProbeData::class,
            input: RealmKeyProbeData::class,
            label: 'Realm key granted records',
            readOnly: true,
        ));
        $registry->loadRealmMap(['tenant' => [
            'realm-key-scoped-records', 'realm-key-closed-records', 'realm-key-granted-records',
        ]]);
        app(RealmResourceRegistry::class)->override(
            'realm-key-closed-records', 'tenant', new RealmResourceOverride(readOnly: true),
        );
        app(RealmResourceRegistry::class)->override(
            'realm-key-granted-records', 'tenant', new RealmResourceOverride(readOnly: true),
        );

        // The host-stamped mount, as the flagship's operator group and tower's Frame routes stamp it.
        Route::prefix('rest/stamped')->name('stamped.')->group(function (): void {
            Particle::mount('realm-key-scoped-records', 'realm-key-scoped-records')->register();
            Particle::mount('realm-key-closed-records', 'realm-key-closed-records')->register();
        });
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'rest/stamped/')) {
                $route->defaults('realm', 'tenant');
            }
        }
        // The same resources mounted in the realm by the builder, with no host stamp.
        Route::prefix('rest/in-realm')->name('in-realm.')->group(function (): void {
            Particle::mount('realm-key-scoped-records', 'realm-key-scoped-records')->inRealm('tenant')->register();
            Particle::mount('realm-key-closed-records', 'realm-key-closed-records')->inRealm('tenant')->register();
            Particle::mount('realm-key-granted-records', 'realm-key-granted-records')
                ->only(['index', 'store'])->inRealm('tenant')->register();
        });
        Route::getRoutes()->refreshNameLookups();
    }

    /** @return array{list: list<string>, show_tenant_row: int, show_central_row: int} */
    private function readScope(string $mount, int $tenantId, int $centralId): array
    {
        $path = '/rest/'.$mount.'/realm-key-scoped-records';
        $names = collect($this->getJson($path)->assertOk()->json('data'))->pluck('name')->sort()->values()->all();

        return [
            'list' => $names,
            'show_tenant_row' => $this->getJson($path.'/'.$tenantId)->status(),
            'show_central_row' => $this->getJson($path.'/'.$centralId)->status(),
        ];
    }

    /** @return array{store: int, update: int, destroy: int} */
    private function writes(string $mount, int $id): array
    {
        $path = '/rest/'.$mount.'/realm-key-closed-records';

        return [
            'store' => $this->postJson($path, ['name' => 'tenant-new'])->status(),
            'update' => $this->putJson($path.'/'.$id, ['name' => 'tenant-after'])->status(),
            'destroy' => $this->deleteJson($path.'/'.$id)->status(),
        ];
    }

    public function test_the_host_stamped_mount_reads_in_its_realm(): void
    {
        // The control: the shape every reader already honoured before L5.
        $tenant = RealmKeyProbeRecord::create(['name' => 'tenant-a']);
        $central = RealmKeyProbeRecord::create(['name' => 'central-b']);

        $this->assertSame(
            ['list' => ['tenant-a'], 'show_tenant_row' => 200, 'show_central_row' => 404],
            $this->readScope('stamped', $tenant->id, $central->id),
        );
    }

    public function test_an_in_realm_mount_reads_exactly_as_the_host_stamped_mount(): void
    {
        $tenant = RealmKeyProbeRecord::create(['name' => 'tenant-a']);
        $central = RealmKeyProbeRecord::create(['name' => 'central-b']);

        $this->assertSame(
            $this->readScope('stamped', $tenant->id, $central->id),
            $this->readScope('in-realm', $tenant->id, $central->id),
        );
    }

    public function test_an_in_realm_mount_carries_the_one_realm_key(): void
    {
        $route = Route::getRoutes()->getByName('in-realm.realm-key-scoped-records.index');

        $this->assertSame('tenant', $route?->defaults['realm'] ?? null);
        $this->assertSame(
            [],
            array_values(array_filter(
                array_keys($route?->defaults ?? []),
                fn (string $key): bool => $key !== 'realm' && str_contains($key, 'realm'),
            )),
        );
    }

    public function test_an_in_realm_mount_honours_a_closing_overlay_like_the_host_stamped_mount(): void
    {
        $record = RealmKeyProbeRecord::create(['name' => 'tenant-before']);

        $this->assertSame(['store' => 405, 'update' => 405, 'destroy' => 405], $this->writes('stamped', $record->id));
        $this->assertSame(['store' => 405, 'update' => 405, 'destroy' => 405], $this->writes('in-realm', $record->id));
        $this->assertSame('tenant-before', $record->fresh()->name);
        $this->assertSame(1, RealmKeyProbeRecord::query()->count());
    }

    public function test_an_in_realm_mount_keeps_a_host_explicit_create(): void
    {
        // The host's only() decides REST routes; the realm gate refuses only what it narrows (L4 amend).
        $this->postJson('/rest/in-realm/realm-key-granted-records', ['name' => 'tenant-granted'])->assertCreated();
        $this->assertSame(1, RealmKeyProbeRecord::query()->count());
    }
}

class RealmKeyProbeRecord extends Model
{
    protected $table = 'realm_key_probe_records';

    protected $guarded = [];

    public $timestamps = false;
}

class RealmKeyProbeData extends BeamData
{
    public function __construct(public string $name) {}
}
