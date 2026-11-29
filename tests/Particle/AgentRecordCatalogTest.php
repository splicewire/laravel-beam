<?php

namespace Splicewire\Beam\Tests\Particle;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Doctor\UndeclaredAgentOfferAudit;
use Splicewire\Beam\Particle\Agent\AgentRecordCatalog;
use Splicewire\Beam\Particle\AgentAccess;
use Splicewire\Beam\Particle\OperationCall;
use Splicewire\Beam\Particle\OperationKind;
use Splicewire\Beam\Particle\ParticleOperation;
use Splicewire\Beam\Particle\ParticleOperationRegistry;
use Splicewire\Beam\Particle\ParticleResource;
use Splicewire\Beam\Particle\ParticleResourceRegistry;
use Splicewire\Beam\Particle\Subject\NoSubject;
use Splicewire\Beam\Tests\TestCase;

/**
 * ai-maturity-angle 09: what list_record_types and describe_record_type answer, built from declarations only. An
 * opted-in declaration is listed and one without the opt-in is not; the ability answer is the shared resolver's; the
 * action's input schema is its input Data's; and no row is ever read.
 */
class AgentRecordCatalogTest extends TestCase
{
    private const ROW_MARKER = 'row-only-label-5f1c';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('catalog_notes', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
        });
        CatalogNote::create(['title' => self::ROW_MARKER]);

        Gate::define('notes.archive', fn (?Authenticatable $user, CatalogNote $note) => true);
        // A subject-free ability is asked on the resolver's entitlement plane, exactly as the HTTP mount asks it.
        Gate::define('entitlement:notes.open', fn (?Authenticatable $user) => $user?->getAuthIdentifier() === 1);

        $this->resource('notes', AgentAccess::Write);
        $this->resource('drafts', false);
        $this->resource('memos', null);
        $this->resource('briefs', false);

        $this->op('notes', 'archive', agent: true);
        $this->op('notes', 'purge', agent: false);
        $this->op('briefs', 'open', agent: true, subjectFree: true);
    }

    public function test_an_opted_in_declaration_is_listed_and_one_without_the_opt_in_is_not(): void
    {
        $types = collect($this->catalog()->list($this->actor(1)))->keyBy('type');

        $this->assertSame('write', $types['notes']['access']);
        $this->assertSame(['archive'], array_column($types['notes']['actions'], 'name'), 'purge declares agent: false');
        $this->assertArrayNotHasKey('drafts', $types, 'agent: false');
        $this->assertArrayNotHasKey('memos', $types, 'agent undeclared');

        // A resource that is not offered itself is listed through an offered op, with no read access.
        $this->assertSame('none', $types['briefs']['access']);
        $this->assertSame([['name' => 'open', 'summary' => 'Open briefs.', 'kind' => 'write']], $types['briefs']['actions']);
    }

    public function test_the_ability_answer_is_the_shared_resolvers(): void
    {
        // notes.open allows only actor 1; the subject-free op is decided at listing time.
        $other = collect($this->catalog()->list($this->actor(2)))->keyBy('type');
        $this->assertArrayNotHasKey('briefs', $other);
        $this->assertNull($this->catalog()->describe($this->actor(2), 'briefs', 'open'));

        // A record-subject op is listed, and the record's check waits for the call (F5).
        $this->assertSame(['archive'], array_column($other['notes']['actions'], 'name'));
    }

    public function test_a_guest_sees_no_resource_without_a_public_read(): void
    {
        $this->assertSame([], $this->catalog()->list(null));
    }

    public function test_the_query_filters_by_type_or_label(): void
    {
        $this->assertSame(['briefs'], array_column($this->catalog()->list($this->actor(1), 'BRIEF'), 'type'));
        $this->assertSame([], $this->catalog()->list($this->actor(1), 'nothing-matches'));
    }

    public function test_describe_derives_fields_from_the_read_data_and_the_action_input_from_its_data(): void
    {
        $type = $this->catalog()->describe($this->actor(1), 'notes');

        $this->assertSame('write', $type['access']);
        $this->assertTrue($type['writable']);
        $this->assertArrayHasKey('title', $type['fields']['properties']);
        $this->assertSame(['archive'], array_column($type['actions'], 'name'));

        $action = $this->catalog()->describe($this->actor(1), 'notes', 'archive');

        $this->assertSame('record', $action['subject']);
        $this->assertSame('write', $action['kind']);
        $this->assertSame('Archive notes.', $action['summary']);
        $this->assertArrayHasKey('reason', $action['input']['properties']);
        $this->assertSame('none', $this->catalog()->describe($this->actor(1), 'briefs', 'open')['subject']);
    }

    public function test_an_unknown_or_unoffered_type_or_action_reads_as_absent(): void
    {
        $this->assertNull($this->catalog()->describe($this->actor(1), 'nope'));
        $this->assertNull($this->catalog()->describe($this->actor(1), 'drafts'));
        $this->assertNull($this->catalog()->describe($this->actor(1), 'notes', 'purge'));
        $this->assertNull($this->catalog()->describe($this->actor(1), 'notes', 'nope'));
    }

    public function test_no_answer_carries_row_data(): void
    {
        $answers = json_encode([
            $this->catalog()->list($this->actor(1)),
            $this->catalog()->describe($this->actor(1), 'notes'),
            $this->catalog()->describe($this->actor(1), 'notes', 'archive'),
        ]);

        $this->assertStringNotContainsString(self::ROW_MARKER, (string) $answers);
    }

    public function test_write_is_refused_on_a_read_only_resource(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ParticleResource(key: 'locked', backing: CatalogNote::class, data: CatalogNoteData::class, readOnly: true, agent: AgentAccess::Write);
    }

    public function test_the_doctor_counts_undeclared_agent_slots_only(): void
    {
        $this->op('memos', 'tidy', agent: null);

        $findings = collect($this->app->make(UndeclaredAgentOfferAudit::class)->run())->keyBy('check');

        $operations = $findings[UndeclaredAgentOfferAudit::CHECK_OPERATIONS];
        $this->assertSame('warn', $operations->status->value);
        $this->assertStringContainsString('memos.tidy', $operations->detail);
        $this->assertStringNotContainsString('notes.purge', $operations->detail);

        $resources = $findings[UndeclaredAgentOfferAudit::CHECK_RESOURCES];
        $this->assertSame('warn', $resources->status->value);
        $this->assertStringContainsString('memos', $resources->detail);
        $this->assertStringNotContainsString('drafts', $resources->detail);
    }

    private function resource(string $key, AgentAccess|false|null $agent): void
    {
        $this->app->make(ParticleResourceRegistry::class)->register(new ParticleResource(
            key: $key,
            backing: CatalogNote::class,
            data: CatalogNoteData::class,
            label: ucfirst($key),
            agent: $agent,
        ));
    }

    private function op(string $resource, string $name, ?bool $agent, bool $subjectFree = false): void
    {
        $this->app->make(ParticleOperationRegistry::class)->register(new ParticleOperation(
            resource: $resource,
            name: $name,
            kind: OperationKind::Write,
            model: CatalogNote::class,
            handle: fn (OperationCall $call) => [],
            ability: $subjectFree ? 'notes.open' : 'notes.archive',
            input: CatalogArchiveInput::class,
            summary: ucfirst($name).' '.$resource.'.',
            subject: $subjectFree ? NoSubject::class : null,
            abilityModel: $subjectFree ? false : null,
            agent: $agent,
        ));
    }

    private function catalog(): AgentRecordCatalog
    {
        return $this->app->make(AgentRecordCatalog::class);
    }

    private function actor(int $id): User
    {
        return (new User)->forceFill(['id' => $id]);
    }
}

class CatalogNote extends Model
{
    protected $table = 'catalog_notes';

    protected $guarded = [];

    public $timestamps = false;
}

class CatalogNoteData extends Data
{
    public function __construct(public int $id, public string $title) {}
}

class CatalogArchiveInput extends Data
{
    public function __construct(public string $reason) {}
}
