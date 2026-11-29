<?php

namespace Splicewire\Beam\Tests\Console;

use App\Models\Ballad;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Splicewire\Beam\Particle\AgentAccess;
use Splicewire\Beam\Particle\ParticleOperationRegistry;
use Splicewire\Beam\Particle\ParticleResourceRegistry;
use Splicewire\Beam\Tests\TestCase;

/**
 * ai-maturity-angle 09: both generators know the `agent:` slot. Omitted, they write `agent: false` (a decision, not the
 * undeclared state the doctor counts); `--agent` emits an offer that passes admission, so a generated `agent: true`
 * never fails its own registration. The host is relocated to a temp directory, as in {@see ParticleGeneratorTest}.
 */
class AgentSlotGeneratorTest extends TestCase
{
    private string $host;

    protected function setUp(): void
    {
        parent::setUp();

        $this->host = sys_get_temp_dir().'/beam-agent-gen-'.Str::random(10);

        File::ensureDirectoryExists($this->host.'/app/Models');
        File::put($this->host.'/composer.json', json_encode(['autoload' => ['psr-4' => ['App\\' => 'app/']]]));
        File::put($this->host.'/app/Models/Ballad.php', "<?php\n\nnamespace App\\Models;\n\nuse Illuminate\\Database\\Eloquent\\Model;\n\nclass Ballad extends Model {}\n");

        $this->app->setBasePath($this->host);

        if (! class_exists(Ballad::class, false)) {
            require_once $this->host.'/app/Models/Ballad.php';
        }
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->host);

        parent::tearDown();
    }

    public function test_an_op_generated_without_agent_declares_agent_false_and_keeps_the_legacy_handler(): void
    {
        $this->artisan('splicewire:beam:make:particle-op', [
            'name' => 'PolishOp', '--resource' => 'ballads', '--model' => 'Ballad', '--kind' => 'write',
        ])->assertSuccessful();

        $op = $this->read('app/Particle/Operations/PolishOp.php');

        $this->assertStringContainsString('agent: false,', $op);
        $this->assertStringContainsString('summary: null,', $op);
        $this->assertStringContainsString('public static function handle(Ballad $model, Request $request, mixed $actor)', $op);
        $this->assertStringContainsString('use Illuminate\Http\Request;', $op);

        $operation = $this->app->make(ParticleOperationRegistry::class)->get('ballads', 'polish');
        $this->assertFalse($operation->agent);
    }

    public function test_an_op_generated_with_agent_is_offered_and_passes_admission(): void
    {
        $this->artisan('splicewire:beam:make:particle-op', [
            'name' => 'RetuneOp', '--resource' => 'ballads', '--model' => 'Ballad', '--kind' => 'write',
            '--agent' => true, '--summary' => 'Retune a ballad to a new key.',
        ])->assertSuccessful();

        $op = $this->read('app/Particle/Operations/RetuneOp.php');

        $this->assertStringContainsString('agent: true,', $op);
        $this->assertStringContainsString("summary: 'Retune a ballad to a new key.',", $op);
        $this->assertStringContainsString('public static function handle(OperationCall $call)', $op);
        $this->assertStringContainsString('use Splicewire\Beam\Particle\OperationCall;', $op);
        $this->assertStringNotContainsString('use Illuminate\Http\Request;', $op);

        $operation = $this->app->make(ParticleOperationRegistry::class)->get('ballads', 'retune');
        $this->assertTrue($operation->offeredToAgents());
        $this->assertSame([], $operation->agentRefusals());
    }

    public function test_a_read_and_a_task_op_generated_with_agent_pass_admission_too(): void
    {
        foreach (['read' => 'PeekOp', 'task' => 'ArchiveOp'] as $kind => $name) {
            $this->artisan('splicewire:beam:make:particle-op', [
                'name' => $name, '--resource' => 'ballads', '--model' => 'Ballad', '--kind' => $kind,
                '--agent' => true, '--summary' => "Run {$kind} on a ballad.",
            ])->assertSuccessful();

            $operation = $this->app->make(ParticleOperationRegistry::class)
                ->get('ballads', Str::kebab(Str::replaceLast('Op', '', $name)));
            $this->assertSame([], $operation->agentRefusals(), $kind);
        }
    }

    public function test_agent_is_refused_for_a_stream_op_and_without_a_summary(): void
    {
        $this->artisan('splicewire:beam:make:particle-op', [
            'name' => 'TickerOp', '--resource' => 'ballads', '--model' => 'Ballad', '--kind' => 'stream',
            '--agent' => true, '--summary' => 'Stream the ballad.',
        ])->expectsOutputToContain('cannot offer a stream')->assertFailed();

        $this->artisan('splicewire:beam:make:particle-op', [
            'name' => 'HushOp', '--resource' => 'ballads', '--model' => 'Ballad', '--kind' => 'write', '--agent' => true,
        ])->expectsOutputToContain('--agent needs --summary')->assertFailed();

        $this->assertFileDoesNotExist($this->host.'/app/Particle/Operations/TickerOp.php');
        $this->assertFileDoesNotExist($this->host.'/app/Particle/Operations/HushOp.php');
    }

    public function test_a_stream_op_declares_agent_false(): void
    {
        $this->artisan('splicewire:beam:make:particle-op', [
            'name' => 'MurmurOp', '--resource' => 'ballads', '--model' => 'Ballad', '--kind' => 'stream',
        ])->assertSuccessful();

        $this->assertStringContainsString('agent: false,', $this->read('app/Particle/Operations/MurmurOp.php'));
    }

    public function test_a_resource_generated_without_agent_declares_agent_false(): void
    {
        $this->artisan('splicewire:beam:make:particle-resource', ['name' => 'Ballad', '--model' => 'Ballad'])
            ->assertSuccessful();

        $source = $this->read('app/Data/BalladData.php');
        $this->assertStringContainsString('agent: false,', $source);
        $this->assertStringNotContainsString('use Splicewire\Beam\Particle\AgentAccess;', $source);
        $this->assertFalse($this->app->make(ParticleResourceRegistry::class)->get('ballads')->agent);
    }

    public function test_a_resource_generated_with_agent_read_or_write_declares_that_access(): void
    {
        $this->artisan('splicewire:beam:make:particle-resource', [
            'name' => 'Ballad', '--model' => 'Ballad', '--agent' => 'write',
        ])->assertSuccessful();

        $source = $this->read('app/Data/BalladData.php');
        $this->assertStringContainsString('agent: AgentAccess::Write,', $source);
        $this->assertStringContainsString('use Splicewire\Beam\Particle\AgentAccess;', $source);
        $this->assertSame(AgentAccess::Write, $this->app->make(ParticleResourceRegistry::class)->get('ballads')->agent);

        $this->artisan('splicewire:beam:make:particle-resource', [
            'name' => 'Chorus', '--key' => 'choruses', '--model' => 'Ballad', '--read-only' => true, '--agent' => 'read',
        ])->assertSuccessful();

        $this->assertStringContainsString('agent: AgentAccess::Read,', $this->read('app/Data/ChorusData.php'));
    }

    public function test_the_resource_generator_refuses_write_on_a_read_only_resource_and_an_unknown_access(): void
    {
        $this->artisan('splicewire:beam:make:particle-resource', [
            'name' => 'Refrain', '--model' => 'Ballad', '--read-only' => true, '--agent' => 'write',
        ])->expectsOutputToContain('--agent=write cannot be offered')->assertFailed();

        $this->artisan('splicewire:beam:make:particle-resource', [
            'name' => 'Verse', '--model' => 'Ballad', '--agent' => 'admin',
        ])->expectsOutputToContain('Unknown --agent [admin]')->assertFailed();
    }

    private function read(string $relative): string
    {
        $path = $this->host.'/'.$relative;
        $this->assertFileExists($path);

        return (string) File::get($path);
    }
}
