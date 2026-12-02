<?php

namespace Splicewire\Beam\Tests\Particle;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Splicewire\Beam\Data\BeamData;
use Splicewire\Beam\Facades\Particle;
use Splicewire\Beam\Particle\OperationKind;
use Splicewire\Beam\Particle\ParticleOperation;
use Splicewire\Beam\Particle\ParticleOperationRegistry;
use Splicewire\Beam\Particle\ParticleResource;
use Splicewire\Beam\Particle\ParticleResourceRegistry;
use Splicewire\Beam\Tests\TestCase;

/**
 * particle-graphql-projection 02, acceptance 4: one realm for a record lookup.
 *
 * A declared `scope` reads the route's realm as its second argument. The REST list has always passed it
 * ({@see \Splicewire\Beam\Particle\ParticleListQuery::scoped()}); REST's record path and the operation transport
 * called the same closure with ONE argument, so on a realm-stamped route the list and the record disagreed about
 * which rows exist. The fixture scope selects the realm's tier, or `base` when it is handed no realm.
 */
class RecordLookupRealmTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('realm_lookup_records', function (Blueprint $table): void {
            $table->id();
            $table->string('tier');
        });
        Gate::before(fn () => true);
        $this->actingAs(new User);

        $this->app->make(ParticleResourceRegistry::class)->register(new ParticleResource(
            key: 'realm-lookup-records',
            backing: RealmLookupRecord::class,
            data: RealmLookupData::class,
            scope: fn (Builder $query, ?string $realm = null): Builder => $query->where('tier', $realm ?? 'base'),
        ));
        $this->app->make(ParticleOperationRegistry::class)->register(new ParticleOperation(
            resource: 'realm-lookup-records',
            name: 'inspect',
            kind: OperationKind::Write,
            ability: 'update',
            input: false,
            handle: fn (RealmLookupRecord $record) => ['data' => ['tier' => $record->tier]],
        ));
        Particle::mount('realm-lookup-records')->register();
        Particle::ops('realm-lookup-records', 'realm-lookup-records', 'inspect');
    }

    /** @return array{base: int, gold: int} */
    private function records(): array
    {
        return [
            'base' => RealmLookupRecord::create(['tier' => 'base'])->id,
            'gold' => RealmLookupRecord::create(['tier' => 'gold'])->id,
        ];
    }

    /** The host's realm boundary, as a route default ({@see \Splicewire\Beam\Particle\ParticleListQuery::scoped()}). */
    private function stampRealm(string $realm): void
    {
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'realm-lookup-records')) {
                $route->defaults('realm', $realm);
            }
        }
    }

    /** @return array{list: list<string>, show: array<string, int>, op: array<string, int>} */
    private function observe(array $ids): array
    {
        $list = array_column($this->getJson('/realm-lookup-records')->assertOk()->json('data'), 'tier');
        sort($list);

        $show = $op = [];
        foreach ($ids as $tier => $id) {
            $show[$tier] = $this->getJson("/realm-lookup-records/{$id}")->status();
            $op[$tier] = $this->postJson("/realm-lookup-records/{$id}/inspect")->status();
        }

        return ['list' => $list, 'show' => $show, 'op' => $op];
    }

    /** Recorded BEFORE the change, and unchanged by it: a route with no realm hands every reader null. */
    public function test_a_null_realm_selects_the_scope_s_null_branch_on_every_reader(): void
    {
        $ids = $this->records();

        $this->assertSame([
            'list' => ['base'],
            'show' => ['base' => 200, 'gold' => 404],
            'op' => ['base' => 200, 'gold' => 404],
        ], $this->observe($ids));
    }

    /** The defect: on a realm-stamped route the record readers must resolve exactly the rows the list lists. */
    public function test_the_record_readers_take_the_route_s_realm_like_the_list(): void
    {
        $ids = $this->records();
        $this->stampRealm('gold');

        $this->assertSame([
            'list' => ['gold'],
            'show' => ['base' => 404, 'gold' => 200],
            'op' => ['base' => 404, 'gold' => 200],
        ], $this->observe($ids));
    }

    /** A realm is the route's own default; a client cannot supply one. */
    public function test_a_client_supplied_realm_is_not_the_route_s_realm(): void
    {
        $ids = $this->records();

        $this->getJson("/realm-lookup-records/{$ids['gold']}?realm=gold")->assertNotFound();
        $this->postJson("/realm-lookup-records/{$ids['gold']}/inspect?realm=gold")->assertNotFound();
    }
}

class RealmLookupRecord extends Model
{
    protected $table = 'realm_lookup_records';

    protected $guarded = [];

    public $timestamps = false;
}

class RealmLookupData extends BeamData
{
    public function __construct(public int $id, public string $tier) {}
}
