<?php

namespace Splicewire\Beam\Tests\Frame;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Schemastud\Frame\FrameServiceProvider;
use Splicewire\Beam\Data\BeamData;
use Splicewire\Beam\Facades\Particle;
use Splicewire\Beam\Particle\Contribution\ResourceContribution;
use Splicewire\Beam\Particle\Contribution\ResourceContributionRegistry;
use Splicewire\Beam\Particle\ParticleResource;
use Splicewire\Beam\Particle\ParticleResourceRegistry;
use Splicewire\Beam\Read\ReadContext;
use Splicewire\Beam\Tests\TestCase;

/**
 * particle-graphql-projection 02, census row "contribution cardinality": which {@see ReadContext} cardinality a
 * contribution's value arm is handed, per reader, through real requests.
 *
 * A contribution may branch on `$ctx->cardinality` (an aggregate it computes per record on a detail read and skips,
 * or batches, on a list). REST hands a list row `Many` and a record `One`. Frame's projection
 * ({@see \Splicewire\Beam\Particle\ParticleFrameResourceHandler::contributed()}) built `ReadContext::detail()` for
 * every row it projected, list rows included: `frame_list` was `One`, recorded 2026-12-02 on laravel-beam 293a124
 * (vendored laravel-frame 3b31bc2). Repaired in the same ticket; `ReadContext::list()` is the record of which is right.
 */
class ContributionCardinalityTodayTest extends TestCase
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
        Schema::create('cardinality_probe_records', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Gate::before(fn () => true);
        $this->actingAs(new User);

        app(ParticleResourceRegistry::class)->register(new ParticleResource(
            key: 'cardinality-probes',
            backing: CardinalityProbeRecord::class,
            data: CardinalityProbeData::class,
            label: 'Cardinality probes',
        ));
        app(ResourceContributionRegistry::class)->register(new ResourceContribution(
            key: 'cardinality-probes',
            as: 'seen',
            data: CardinalitySeenData::class,
            value: fn (Model $record, ReadContext $ctx): CardinalitySeenData => new CardinalitySeenData($ctx->cardinality->name),
        ));
        Particle::mount('cardinality-probes')->register();
    }

    public function test_the_cardinality_each_reader_hands_a_contribution_today(): void
    {
        $id = CardinalityProbeRecord::create(['name' => 'One'])->id;

        $seen = [
            'rest_list' => $this->getJson('/cardinality-probes')->assertOk()->json('data.0.seen.cardinality'),
            'rest_record' => $this->getJson("/cardinality-probes/{$id}")->assertOk()->json('data.seen.cardinality'),
            'frame_list' => $this->getJson('/frame/resources/cardinality-probes')->assertOk()->json('data.0.seen.cardinality'),
            'frame_record' => $this->getJson("/frame/resources/cardinality-probes/records/{$id}")->assertOk()->json('data.seen.cardinality'),
        ];

        // frame_record is null, not a cardinality: an editable resource read by a signed-in actor is shown through
        // its EDIT projection (handler show(), the form pre-fill, by design), which carries no contributions.
        $this->assertSame(
            ['rest_list' => 'Many', 'rest_record' => 'One', 'frame_list' => 'Many', 'frame_record' => null],
            $seen,
        );
    }
}

class CardinalityProbeRecord extends Model
{
    protected $table = 'cardinality_probe_records';

    protected $guarded = [];

    public $timestamps = false;
}

class CardinalityProbeData extends BeamData
{
    public function __construct(public int $id, public string $name) {}
}

class CardinalitySeenData extends BeamData
{
    public function __construct(public string $cardinality) {}
}
