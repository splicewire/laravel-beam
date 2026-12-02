<?php

namespace Splicewire\Beam\Tests\Particle;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Http\Particle\ParticleOperationController;
use Splicewire\Beam\Particle\DetachedRequest;
use Splicewire\Beam\Particle\OperationCall;
use Splicewire\Beam\Particle\OperationInvoker;
use Splicewire\Beam\Particle\OperationKind;
use Splicewire\Beam\Particle\ParticleOperation;
use Splicewire\Beam\Particle\Subject\NoSubject;
use Splicewire\Beam\Tests\TestCase;

/**
 * ai-maturity-angle 09: an op opts in with `agent: true`, is refused when it cannot be safely offered (Ruling 3), and runs
 * through {@see OperationInvoker} on a {@see DetachedRequest} carrying only the input and the actor. {@see OperationInvoker::check()}
 * is ticket 02's propose-time entry: everything before the handler, and the same refusals.
 */
class AgentOperationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('agent_ledgers', function (Blueprint $table): void {
            $table->id();
            $table->string('label');
        });
        AgentLedger::create(['label' => 'one']);
        Gate::define('ledger.tally', fn (?Authenticatable $user, AgentLedger $ledger) => $user !== null);
    }

    // ── admission (Ruling 3) ──────────────────────────────────────────────────────────────────────────

    public function test_a_conformant_op_is_admitted_and_offered(): void
    {
        $operation = $this->op();

        $this->assertTrue($operation->offeredToAgents());
        $this->assertSame([], $operation->agentRefusals());
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function refusals(): array
    {
        return [
            'no string ability' => [['ability' => null], 'no string `ability:`'],
            'no summary' => [['summary' => null], 'no `summary:`'],
            'legacy handler' => [['handle' => fn ($model, $request, $actor) => []], 'exactly one `OperationCall`'],
            'stream kind' => [['kind' => OperationKind::Stream, 'output' => null], 'a Stream'],
            'custom subject' => [['subject' => AgentCustomSubject::class], 'subject resolver'],
            'non-Data input' => [['input' => AgentLedger::class], 'is not declared as a Data class or `false`'],
        ];
    }

    /** @param  array<string, mixed>  $overrides */
    #[DataProvider('refusals')]
    public function test_agent_true_is_refused_at_registration_naming_the_cause(array $overrides, string $cause): void
    {
        try {
            $this->op($overrides);
            $this->fail('agent: true was admitted for an op that breaks Ruling 3');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('declares `agent: true`, which is refused', $e->getMessage());
            $this->assertStringContainsString($cause, $e->getMessage());
        }
    }

    public function test_the_same_op_registers_when_it_declares_agent_false_or_leaves_it_undeclared(): void
    {
        $legacy = ['handle' => fn ($model, $request, $actor) => [], 'summary' => null];

        $this->assertFalse($this->op($legacy + ['agent' => false])->offeredToAgents());
        $this->assertTrue($this->op($legacy + ['agent' => null])->agentUndeclared());
    }

    public function test_the_subject_free_and_record_subjects_are_admitted(): void
    {
        Gate::define('ledger.open', fn (?Authenticatable $user) => $user !== null);

        $operation = $this->op(['subject' => NoSubject::class, 'abilityModel' => false, 'ability' => 'ledger.open']);

        $this->assertSame([], $operation->agentRefusals());
    }

    // ── the invoker on a detached request ─────────────────────────────────────────────────────────────

    public function test_a_detached_call_runs_the_handler_with_only_the_input_and_the_actor(): void
    {
        $seen = null;
        $operation = $this->op(['handle' => function (OperationCall $call) use (&$seen) {
            $seen = $call;

            return ['tallied' => $call->input->count];
        }]);

        $result = $this->invoker()->invoke($operation, ['id' => 1], ['count' => '3'], $actor = $this->actor(), null, null);

        // The same finish() as HTTP: a bare array payload with no declared `output:` is returned as it is.
        $this->assertSame(['tallied' => 3], $this->payload($result));
        $this->assertInstanceOf(DetachedRequest::class, $seen->context->request);
        $this->assertSame($actor, $seen->context->request->user());
        $this->assertSame($actor, $seen->context->actor);
        $this->assertSame(1, $seen->context->subject->getKey());
        $this->assertSame(3, $seen->input->count);
    }

    public function test_a_detached_call_is_authorized_and_validated_like_http(): void
    {
        $operation = $this->op();

        try {
            $this->invoker()->invoke($operation, ['id' => 1], ['count' => 1], null, null, null);
            $this->fail('a null actor ran a gated op');
        } catch (AuthorizationException) {
        }

        $this->expectException(ValidationException::class);
        $this->invoker()->invoke($operation, ['id' => 1], ['count' => 'many'], $this->actor(), null, null);
    }

    public function test_a_detached_task_is_always_queued_and_answers_with_the_job_reference(): void
    {
        Bus::fake();
        $operation = $this->op([
            'kind' => OperationKind::Task,
            'handle' => fn (OperationCall $call) => new AgentTallyJob($call->input->count),
        ]);

        // `async: false` is an HTTP query switch; a tool call cannot hold the request open for a synchronous task.
        $result = $this->invoker()->invoke(
            $operation, ['id' => 1], ['count' => 2, ParticleOperationController::ASYNC => false], $this->actor(), null, null,
        );

        $this->assertIsArray($result);
        $this->assertTrue($result['queued']);
        $this->assertArrayHasKey('job', $result);
        Bus::assertDispatched(AgentTallyJob::class, fn (AgentTallyJob $job) => $job->count === 2);
    }

    public function test_a_signature_never_admits_a_detached_call(): void
    {
        Route::post('/agent-signed', fn () => null)->name('agent.signed');
        $url = URL::signedRoute('agent.signed');
        $operation = $this->op(['signed' => true]);

        // The control: on a real request a valid signature stands in for the ability, so a guest is admitted.
        $real = Request::create($url, 'POST', ['count' => 1]);
        $this->assertTrue($real->hasValidSignature());
        $this->assertNull($this->invoker()->check($operation, ['id' => 1], ['count' => 1], null, null, null, $real));

        $detached = DetachedRequest::create($url, 'POST', ['count' => 1]);
        $this->assertTrue($detached->hasValidSignature());
        $this->expectException(AuthorizationException::class);
        $this->invoker()->check($operation, ['id' => 1], ['count' => 1], null, null, null, $detached);
    }

    // ── check(): the propose-time entry (the 02 → 09 notice) ──────────────────────────────────────────

    public function test_check_admits_without_running_the_handler(): void
    {
        $ran = false;
        $operation = $this->op(['handle' => function (OperationCall $call) use (&$ran) {
            $ran = true;

            return [];
        }]);

        $this->assertNull($this->invoker()->check($operation, ['id' => 1], ['count' => 1], $this->actor(), null, null));
        $this->assertFalse($ran, 'check() must stop before the handler');
    }

    public function test_check_refuses_with_the_same_errors_as_invoke(): void
    {
        $operation = $this->op();

        foreach (['invoke', 'check'] as $entry) {
            try {
                $this->invoker()->{$entry}($operation, ['id' => 1], ['count' => 1], null, null, null);
                $this->fail("{$entry} admitted a null actor");
            } catch (AuthorizationException $e) {
                $denied[$entry] = $e::class;
            }

            try {
                $this->invoker()->{$entry}($operation, ['id' => 1], [], $this->actor(), null, null);
                $this->fail("{$entry} admitted missing input");
            } catch (ValidationException $e) {
                $invalid[$entry] = $e->errors();
            }
        }

        $this->assertSame($denied['invoke'], $denied['check']);
        $this->assertSame($invalid['invoke'], $invalid['check']);
    }

    public function test_a_detached_request_carries_only_the_input_and_the_actor(): void
    {
        $request = DetachedRequest::for(['count' => 4], $actor = $this->actor());

        $this->assertSame(['count' => 4], $request->all());
        $this->assertSame('POST', $request->method());
        $this->assertSame($actor, $request->user());
        $this->assertNull(DetachedRequest::for([], null)->user());
    }

    // ── helpers ───────────────────────────────────────────────────────────────────────────────────────

    /** @param  array<string, mixed>  $overrides */
    private function op(array $overrides = []): ParticleOperation
    {
        $arguments = $overrides + [
            'resource' => 'agent-ledgers',
            'name' => 'tally',
            'kind' => OperationKind::Write,
            'model' => AgentLedger::class,
            'handle' => fn (OperationCall $call) => ['tallied' => $call->input?->count],
            'ability' => 'ledger.tally',
            'input' => AgentTallyInput::class,
            'summary' => 'Tally a ledger.',
            'agent' => true,
        ];

        return new ParticleOperation(...$arguments);
    }

    private function invoker(): OperationInvoker
    {
        return $this->app->make(OperationInvoker::class);
    }

    private function actor(): User
    {
        return (new User)->forceFill(['id' => 7]);
    }

    private function payload(mixed $result): mixed
    {
        return $result instanceof \Illuminate\Http\JsonResponse ? $result->getData(true) : (
            $result instanceof \Illuminate\Contracts\Support\Responsable
                ? $result->toResponse(Request::create('/'))->getData(true)
                : $result
        );
    }
}

class AgentLedger extends Model
{
    protected $table = 'agent_ledgers';

    protected $guarded = [];

    public $timestamps = false;
}

class AgentTallyInput extends Data
{
    public function __construct(public int $count) {}
}

class AgentTallyJob implements \Illuminate\Contracts\Queue\ShouldQueue
{
    public function __construct(public int $count) {}

    public function handle(): void {}
}

class AgentCustomSubject implements \Splicewire\Beam\Particle\Subject\ResolvesOperationSubject
{
    public static function pathParameters(): array
    {
        return ['id'];
    }

    public function yieldsSubject(): bool
    {
        return true;
    }

    public function resolve(ParticleOperation $operation, array $parameters, mixed $actor, ?string $realm = null): ?object
    {
        return null;
    }
}
