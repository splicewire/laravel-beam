<?php

namespace Splicewire\Beam\Tests\Frame;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Schemastud\Frame\FrameServiceProvider;
use Spatie\LaravelData\Attributes\MapInputName;
use Splicewire\Beam\Data\BeamData;
use Splicewire\Beam\Facades\Particle;
use Splicewire\Beam\Particle\ParticleResource;
use Splicewire\Beam\Particle\ParticleResourceRegistry;
use Splicewire\Beam\Tests\TestCase;

/**
 * particle-graphql-projection 02, acceptance 3: Frame's record lookup with a declared `routeKey`, MEASURED, not changed.
 *
 * Frame's `find()` ({@see \Splicewire\Beam\Particle\ParticleFrameResourceHandler}) resolves by primary key; REST's
 * record path resolves by the declared `routeKey`. Which one is right is the owner's batch item, so this class records
 * today's behaviour on both row shapes a host can declare, through the real requests an editor makes: list, open the
 * id the list handed out, save it.
 *
 *   - `route-key-ids`: the read DTO carries the route-key value as its `id`;
 *   - `primary-key-ids`: the read DTO carries the primary key as its `id` and the route key beside it.
 *
 * Recorded 2026-12-02 on laravel-beam 293a124 (vendored laravel-frame 3b31bc2). A change to either half fails here
 * by design: the owner's ruling is what moves it.
 */
class FrameRouteKeyLookupTodayTest extends TestCase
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
        Schema::create('route_key_lookup_records', function (Blueprint $table): void {
            $table->id();
            $table->string('slug')->unique();
            $table->string('name');
        });
        Gate::before(fn () => true);
        $this->actingAs(new User);

        $registry = app(ParticleResourceRegistry::class);
        $registry->register(new ParticleResource(
            key: 'route-key-ids',
            backing: RouteKeyLookupRecord::class,
            data: RouteKeyAsIdData::class,
            input: RouteKeyLookupInput::class,
            label: 'Route key ids',
            routeKey: 'slug',
        ));
        $registry->register(new ParticleResource(
            key: 'primary-key-ids',
            backing: RouteKeyLookupRecord::class,
            data: PrimaryKeyAsIdData::class,
            input: RouteKeyLookupInput::class,
            label: 'Primary key ids',
            routeKey: 'slug',
        ));
        Particle::mount('route-key-ids')->register();
        Particle::mount('primary-key-ids')->register();

        // A primary key that can never equal a slug, so a lookup by either column is unambiguous.
        RouteKeyLookupRecord::create(['id' => 41, 'slug' => 'alpha', 'name' => 'Before']);
    }

    /** @return array{listed: mixed, open: int, save: int, rest_open: int} */
    private function walk(string $key): array
    {
        $listed = $this->getJson("/frame/resources/{$key}")->assertOk()->json('data.0.id');

        return [
            'listed' => $listed,
            'open' => $this->getJson("/frame/resources/{$key}/records/{$listed}")->status(),
            'save' => $this->putJson("/frame/resources/{$key}/records/{$listed}", ['name' => 'After'])->status(),
            'rest_open' => $this->getJson("/{$key}/{$listed}")->status(),
        ];
    }

    public function test_rows_carrying_the_route_key_as_id_today(): void
    {
        $this->assertSame(
            ['listed' => 'alpha', 'open' => 404, 'save' => 404, 'rest_open' => 200],
            $this->walk('route-key-ids'),
        );
    }

    public function test_rows_carrying_the_primary_key_as_id_today(): void
    {
        $this->assertSame(
            ['listed' => 41, 'open' => 200, 'save' => 200, 'rest_open' => 404],
            $this->walk('primary-key-ids'),
        );
    }
}

class RouteKeyLookupRecord extends Model
{
    protected $table = 'route_key_lookup_records';

    protected $guarded = [];

    public $timestamps = false;
}

class RouteKeyAsIdData extends BeamData
{
    public function __construct(
        #[MapInputName('slug')]
        public string $id,
        public string $name,
    ) {}
}

class PrimaryKeyAsIdData extends BeamData
{
    public function __construct(public int $id, public string $slug, public string $name) {}
}

class RouteKeyLookupInput extends BeamData
{
    public function __construct(public string $name) {}
}
