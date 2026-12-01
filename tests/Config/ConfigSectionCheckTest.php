<?php

namespace Splicewire\Beam\Tests\Config;

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use LogicException;
use Schemastud\Frame\FrameServiceProvider;
use Splicewire\Beam\Config\ConfigSectionReader;
use Splicewire\Beam\Config\ConfigSectionRegistry;
use Splicewire\Beam\Config\Overrides\ConfigOverlay;
use Splicewire\Beam\Config\Overrides\ConfigOverrideScope;
use Splicewire\Beam\Config\Overrides\ConfigOverrideStore;
use Splicewire\Beam\Config\Overrides\ConfigTenantOverlay;
use Splicewire\Beam\Enums\ConfigTier;
use Splicewire\Beam\Facades\Beam;
use Splicewire\Beam\Facades\Particle;
use Splicewire\Beam\Localization\CodedValidationException;
use Splicewire\Beam\Particle\Ops\Config\PublishConfigOp;
use Splicewire\Beam\Particle\Ops\Config\SaveConfigDraftOp;
use Splicewire\Beam\Realm\Contracts\TenancyContext;
use Splicewire\Beam\Tests\Fixtures\Config\CheckedSection;
use Splicewire\Beam\Tests\Fixtures\Config\ConfigOperatorActor;
use Splicewire\Beam\Tests\Fixtures\Config\EnterFakeTenant;
use Splicewire\Beam\Tests\Fixtures\Config\FakeTenancyContext;
use Splicewire\Beam\Tests\TestCase;

/**
 * config-sections 34: a section that implements `ChecksOverrides` refuses a write by how its keys resolve together.
 * {@see CheckedSection} says "a needs b". The operator tier is on `central`, a tenant's tier in its own SQLite file, as in
 * {@see ConfigTenantTierTest}; beam-tenancy proves the tenant cases on schema, pooled and isolated tenants.
 */
class ConfigSectionCheckTest extends TestCase
{
    private const FIXTURES = __DIR__.'/../Fixtures/Config';

    /** @var array<string, string> connection => its SQLite file */
    private static array $files = [];

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), FrameServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('database.default', 'testing');

        foreach (self::$files as $connection => $file) {
            $app['config']->set("database.connections.{$connection}", ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => false]);
        }

        $app['config']->set('auth.providers.users.model', ConfigOperatorActor::class);
        $app['config']->set('cache.default', 'array');
    }

    protected function setUp(): void
    {
        foreach (['testing', 'central', 'tenant_a'] as $connection) {
            $stem = tempnam(sys_get_temp_dir(), "beam-cs34-{$connection}-");
            @unlink($stem);
            self::$files[$connection] = $stem.'.sqlite';
            touch(self::$files[$connection]);
        }

        parent::setUp();

        foreach (['central', 'tenant_a'] as $connection) {
            $default = DB::getDefaultConnection();
            DB::setDefaultConnection($connection);

            try {
                foreach (['create_beam_versions_table', 'create_beam_config_overrides_table', 'create_beam_config_locks_table'] as $stub) {
                    (require __DIR__.'/../../database/migrations/shared/'.$stub.'.php.stub')->up();
                }
            } finally {
                DB::setDefaultConnection($default);
            }
        }

        Schema::create('config_read_actors', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        ConfigOperatorActor::create(['name' => 'operator']);
        ConfigOperatorActor::create(['name' => 'tenant-admin']);
        Gate::define('entitlement:os.operate', fn (?ConfigOperatorActor $actor): bool => $actor?->name === 'operator');
        Gate::define('tenant.config.operate', fn (?ConfigOperatorActor $actor): bool => $actor?->name === 'tenant-admin');

        $this->app->instance(FakeTenancyContext::class, new FakeTenancyContext);
        $this->app->instance(TenancyContext::class, app(FakeTenancyContext::class));

        CheckedSection::$calls = [];
        CheckedSection::$pointer = '/a';

        config()->set('qchecked', require self::FIXTURES.'/package/qchecked.php');
        $this->app->when(ConfigSectionReader::class)->needs('$configDirectory')->give(realpath(self::FIXTURES.'/host'));
        $this->app->instance(ConfigSectionRegistry::class, new ConfigSectionRegistry);
        foreach ([ConfigOverrideStore::class, ConfigOverlay::class, ConfigTenantOverlay::class] as $singleton) {
            $this->app->forgetInstance($singleton);
        }
        app(ConfigSectionRegistry::class)->section(CheckedSection::class, owner: 'acme/qchecked', packageFile: realpath(self::FIXTURES.'/package/qchecked.php'));

        Particle::ops('beam-config', 'beam-config', [SaveConfigDraftOp::class, PublishConfigOp::class]);
        Particle::mount('beam-config')->register();

        config()->set('beam.core.config_overrides.tenant_ability', 'tenant.config.operate');
        $this->app->make(HttpKernel::class)->pushMiddleware(EnterFakeTenant::class);
        Route::get('/_probe/qchecked', fn () => ['root' => config('qchecked')]);

        app(ConfigOverlay::class)->sync();
    }

    protected function tearDown(): void
    {
        CheckedSection::$calls = [];
        CheckedSection::$pointer = '/a';

        parent::tearDown();

        foreach (self::$files as $file) {
            @unlink($file);
        }
    }

    private function set(string $pointer, mixed $value, ?string $tenant = null): TestResponse
    {
        $this->actingAs(ConfigOperatorActor::query()->where('name', $tenant === null ? 'operator' : 'tenant-admin')->firstOrFail());

        return $this->postJson('/beam-config/save-draft', ['root' => 'qchecked', 'pointer' => $pointer, 'op' => 'set', 'value' => json_encode($value)], $tenant === null ? [] : ['X-Tenant' => $tenant]);
    }

    private function publish(?string $tenant = null): TestResponse
    {
        $this->actingAs(ConfigOperatorActor::query()->where('name', $tenant === null ? 'operator' : 'tenant-admin')->firstOrFail());

        return $this->postJson('/beam-config/publish', ['root' => 'qchecked'], $tenant === null ? [] : ['X-Tenant' => $tenant]);
    }

    /** @return array<string, mixed> */
    private function probe(?string $tenant = null): array
    {
        return $this->getJson('/_probe/qchecked', $tenant === null ? [] : ['X-Tenant' => $tenant])->assertOk()->json('root');
    }

    private function hop(string $id, callable $inside): mixed
    {
        $context = app(FakeTenancyContext::class);
        $context->enter($id);

        try {
            app(ConfigTenantOverlay::class)->apply();

            return $inside(app(ConfigOverrideStore::class));
        } finally {
            app(ConfigTenantOverlay::class)->revert();
            $context->leave();
        }
    }

    private function tenantScope(): ConfigOverrideScope
    {
        return $this->hop('a', fn (ConfigOverrideStore $store): ConfigOverrideScope => $store->scope('qchecked'));
    }

    private function refused(callable $write): CodedValidationException
    {
        try {
            $write();
        } catch (CodedValidationException $e) {
            return $e;
        }

        $this->fail('The write was admitted; the section check should have refused it.');
    }

    /** The operator publishes b, so a tenant's candidate inherits it. */
    private function operatorPublishesB(array $b): void
    {
        $this->set('/b', $b)->assertOk();
        $this->publish()->assertOk();
    }

    private function assertRefusedOnA(TestResponse $response): void
    {
        $response->assertStatus(422);
        $this->assertSame(['message', 'errors', 'codes'], array_keys($response->json()));
        $this->assertSame(['/a'], array_keys($response->json('errors')));
        $this->assertSame(['Set b before turning a on.'], $response->json('errors')['/a']);
        $this->assertSame(['/a' => ['fixture_code']], $response->json('codes'));
    }

    public function test_the_check_sees_the_governed_candidate_and_the_writing_tier_with_the_operator_value_at_the_tenant_tier(): void
    {
        $this->set('/b', ['reviewer'])->assertOk();
        $operatorSave = end(CheckedSection::$calls);
        $this->assertSame(ConfigTier::Operator, $operatorSave['tier']);
        $this->assertSame(['a' => false, 'b' => ['reviewer'], 'label' => 'base'], $operatorSave['candidate']);

        $this->publish()->assertOk();

        $this->set('/a', true, 'a')->assertOk();
        $tenantSave = end(CheckedSection::$calls);
        $this->assertSame(ConfigTier::Tenant, $tenantSave['tier']);
        $this->assertSame(['a' => true, 'b' => ['reviewer'], 'label' => 'base'], $tenantSave['candidate'], "the tenant's candidate carries the operator's published b");
    }

    public function test_a_refused_save_answers_422_with_the_code_under_the_pointer_and_appends_nothing(): void
    {
        $this->set('/label', 'kept')->assertOk();
        $before = app(ConfigOverrideStore::class)->scope('qchecked');
        $revisions = DB::connection('central')->table(Beam::table('config_overrides'))->count();
        $versions = count(app(ConfigOverrideStore::class)->versionsOf('qchecked'));

        $this->assertRefusedOnA($this->set('/a', true));

        $after = app(ConfigOverrideStore::class)->scope('qchecked');
        $this->assertSame($revisions, DB::connection('central')->table(Beam::table('config_overrides'))->count(), 'no revision is appended');
        $this->assertSame($versions, count(app(ConfigOverrideStore::class)->versionsOf('qchecked')), 'no version is minted');
        $this->assertSame($before->head_version, $after->head_version);
        $this->assertSame(array_keys($before->draft), array_keys($after->draft), 'the draft is unchanged');

        // A tenant's first save refused: its lazily created scope row rolls back with the transaction.
        $this->assertRefusedOnA($this->set('/a', true, 'a'));
        $this->assertSame(0, DB::connection('tenant_a')->table(Beam::table('config_scopes'))->count());
        $this->assertSame(0, DB::connection('tenant_a')->table(Beam::table('config_overrides'))->count());
    }

    public function test_the_rule_judges_the_resulting_state_so_emptying_b_while_a_is_on_is_refused_too(): void
    {
        $this->set('/b', ['reviewer'], 'a')->assertOk();
        $this->set('/a', true, 'a')->assertOk();

        $this->assertRefusedOnA($this->set('/b', [], 'a'));
        $this->set('/a', false, 'a')->assertOk();
        $this->set('/b', [], 'a')->assertOk();
    }

    public function test_a_misdeclared_check_naming_an_undeclared_pointer_is_a_logic_exception(): void
    {
        CheckedSection::$pointer = '/nope';

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('a pointer the section does not declare');

        app(ConfigOverrideStore::class)->saveDraft('qchecked', [['pointer' => '/a', 'op' => 'set', 'value' => true]]);
    }

    public function test_publish_and_publish_version_head_refuse_a_draft_a_lower_tier_made_stale_while_a_rollback_admits_it(): void
    {
        $this->operatorPublishesB(['reviewer']);
        $this->set('/label', 'tenant', 'a')->assertOk();
        $older = $this->tenantScope()->head_version;
        $this->set('/a', true, 'a')->assertOk();
        $head = $this->tenantScope()->head_version;

        // The operator empties b after the tenant saved: the tenant's draft is now a-without-b.
        $this->operatorPublishesB([]);

        $this->assertRefusedOnA($this->publish('a'));
        $this->assertNull($this->tenantScope()->published_version, 'the pin is unmoved');
        $this->assertSame('base', $this->probe('a')['label'], 'nothing was applied');

        $refusal = $this->refused(fn () => $this->hop('a', fn (ConfigOverrideStore $store) => $store->publishVersion('qchecked', (string) $head)));
        $this->assertSame(['/a' => ['fixture_code']], $refusal->codes());
        $this->assertNull($this->tenantScope()->published_version);

        $this->hop('a', fn (ConfigOverrideStore $store) => $store->publishVersion('qchecked', (string) $older));
        $this->assertSame((string) $older, (string) $this->tenantScope()->published_version, 'a move to an older version is not checked');
        $this->assertSame('tenant', $this->probe('a')['label']);

        $this->hop('a', fn (ConfigOverrideStore $store) => $store->publishVersion('qchecked', null));
        $this->assertNull($this->tenantScope()->published_version, 'a move to null (removing the override) is not checked');
    }

    public function test_a_rollback_to_a_version_that_is_now_true_with_empty_is_admitted(): void
    {
        $this->operatorPublishesB(['reviewer']);
        $this->set('/a', true, 'a')->assertOk();
        $this->publish('a')->assertOk();
        $onWithInheritedB = $this->tenantScope()->head_version;
        $this->set('/b', ['own'], 'a')->assertOk();
        $this->publish('a')->assertOk();

        $this->operatorPublishesB([]);

        $this->hop('a', fn (ConfigOverrideStore $store) => $store->publishVersion('qchecked', (string) $onWithInheritedB));

        $this->assertSame((string) $onWithInheritedB, (string) $this->tenantScope()->published_version);
        $effective = $this->probe('a');
        $this->assertTrue($effective['a']);
        $this->assertSame([], $effective['b'], 'the effective pair is true-with-empty: recovery is never refusable');
    }

    public function test_restore_of_a_now_invalid_version_is_admitted_as_a_draft_and_the_publish_that_follows_is_refused(): void
    {
        $this->operatorPublishesB(['reviewer']);
        $this->set('/a', true, 'a')->assertOk();
        $this->publish('a')->assertOk();
        $invalidNow = $this->tenantScope()->head_version;
        $this->set('/a', false, 'a')->assertOk();
        $this->publish('a')->assertOk();
        $published = $this->tenantScope()->published_version;

        $this->operatorPublishesB([]);

        $restored = $this->hop('a', fn (ConfigOverrideStore $store): ConfigOverrideScope => $store->restore('qchecked', (string) $invalidNow));
        $this->assertNotSame($published, $restored->head_version, 'the restore is admitted as a new draft version');

        $this->assertRefusedOnA($this->publish('a'));
        $this->assertSame($published, $this->tenantScope()->published_version);
        $this->assertFalse($this->probe('a')['a']);
    }
}
