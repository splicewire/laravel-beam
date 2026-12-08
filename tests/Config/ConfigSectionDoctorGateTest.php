<?php

namespace Splicewire\Beam\Tests\Config;

use Rushing\Doctor\DoctorFailed;
use Rushing\Doctor\DoctorRegistration;
use Rushing\Doctor\DoctorRunner;
use Rushing\Doctor\DoctorStatus;
use Splicewire\Beam\Config\ConfigSectionRegistry;
use Splicewire\Beam\Doctor\BeamDoctorManifest;
use Splicewire\Beam\Doctor\BootReadConfigAudit;
use Splicewire\Beam\Doctor\ConfigSectionCoverageAudit;
use Splicewire\Beam\Tests\Fixtures\Config\Cs13CopySection;
use Splicewire\Beam\Tests\Fixtures\Config\Cs13GateBootReadProvider;
use Splicewire\Beam\Tests\Fixtures\Config\Cs13GateCleanProvider;
use Splicewire\Beam\Tests\Fixtures\Config\Cs13GateSection;
use Splicewire\Beam\Tests\Fixtures\Config\NestChildSection;
use Splicewire\Beam\Tests\Fixtures\Config\NestParentSection;
use Splicewire\Beam\Tests\TestCase;

/**
 * Box 4 of config-sections ticket 13: the doctor's config-sections tier (the two config audits, as beam registers them)
 * fails on a planted uncovered key and on a planted boot read of a live key, and passes otherwise.
 *
 * The tier runs through {@see DoctorRunner} over beam's own manifest registrations, so the `gate: true` the provider
 * declares is what stops it. The census is the suite's real install: its undeclared beam roots report Warn and do not
 * block, which the clean case proves.
 */
class ConfigSectionDoctorGateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(ConfigSectionRegistry::class, new ConfigSectionRegistry);
        app(ConfigSectionRegistry::class)->section(Cs13GateSection::class, owner: 'splicewire/laravel-beam');
        config()->set('cs13.gate', ['enabled' => true, 'label' => 'gate']);

        $this->scanning([Cs13GateCleanProvider::class]);
    }

    /** @param list<class-string> $providers the providers the boot-read audit scans */
    private function scanning(array $providers): void
    {
        $this->app->instance(BootReadConfigAudit::class, new BootReadConfigAudit(app(ConfigSectionRegistry::class), $providers));
    }

    /** @return list<DoctorRegistration> beam's registrations of the two config audits, as the provider registered them */
    private function tier(): array
    {
        $tier = array_values(array_filter(
            app(BeamDoctorManifest::class)->registrations(),
            static fn (DoctorRegistration $registration): bool => in_array($registration->audit, [ConfigSectionCoverageAudit::class, BootReadConfigAudit::class], true),
        ));

        $this->assertCount(2, $tier, 'beam registers both config audits');

        return $tier;
    }

    private function failure(): DoctorFailed
    {
        try {
            app(DoctorRunner::class)->run($this->tier());
        } catch (DoctorFailed $failed) {
            return $failed;
        }

        $this->fail('the config-sections tier passed, but a gate audit should have failed it');
    }

    /** @return list<string> the details of the findings that blocked the run */
    private function failed(DoctorFailed $failed): array
    {
        return array_values(array_map(static fn ($finding): string => $finding->detail, $failed->blocking));
    }

    public function test_both_config_audits_are_registered_as_gates(): void
    {
        foreach ($this->tier() as $registration) {
            $this->assertTrue($registration->gate, "{$registration->audit} gates the doctor");
        }
    }

    public function test_the_tier_passes_a_described_section_and_a_provider_that_reads_only_a_deploy_key(): void
    {
        $report = app(DoctorRunner::class)->run($this->tier());

        $this->assertNotSame(DoctorStatus::Fail, $report->worst(), 'nothing in the tier fails');
    }

    /**
     * config-sections 13: a gated parent whose package file holds a child root's block. Without the nested-root rule the
     * child's keys were uncovered in the parent, and the parent's package defaults (child block included) were checked
     * against the parent's schema.
     */
    public function test_the_doctor_gate_passes_a_parent_whose_package_file_holds_a_child_root(): void
    {
        $fixtures = __DIR__.'/../Fixtures/Config';
        config()->set('nest', array_merge(require $fixtures.'/package/nest.php', require $fixtures.'/host/nest.php'));
        app(ConfigSectionRegistry::class)
            ->section(NestParentSection::class, owner: 'splicewire/laravel-beam', packageFile: realpath($fixtures.'/package/nest.php'))
            ->section(NestChildSection::class, owner: 'splicewire/laravel-beam');

        $report = app(DoctorRunner::class)->run($this->tier());

        $this->assertNotSame(DoctorStatus::Fail, $report->worst(), 'nothing in the tier fails');
    }

    public function test_the_tier_fails_on_a_planted_uncovered_key(): void
    {
        config()->set('cs13.gate.planted', 'nobody describes me');

        $failed = $this->failed($this->failure());

        $this->assertCount(1, $failed, implode("\n", $failed));
        $this->assertStringContainsString('cs13.gate: 1 key(s) in config() are covered by no section key', $failed[0]);
        $this->assertStringContainsString('/planted', $failed[0]);
    }

    public function test_the_tier_fails_on_a_planted_key_with_no_title_or_the_generator_stub(): void
    {
        app(ConfigSectionRegistry::class)->section(Cs13CopySection::class, owner: 'splicewire/laravel-beam');
        config()->set('cs13.copy', ['untitled' => 'a', 'stubbed' => 'b', 'described' => 'c', 'near' => 'd', 'inner' => ['stubbed' => 'e']]);

        $failed = $this->failed($this->failure());

        $this->assertCount(1, $failed, implode("\n", $failed));
        $this->assertStringContainsString('cs13.copy: 3 key(s) have no description', $failed[0]);
        $this->assertStringContainsString('no title', $failed[0]);

        foreach (['/untitled', '/stubbed', '/inner/stubbed'] as $pointer) {
            $this->assertStringContainsString($pointer, $failed[0]);
        }
    }

    public function test_the_tier_fails_on_a_planted_boot_read_of_a_live_key(): void
    {
        $this->scanning([Cs13GateCleanProvider::class, Cs13GateBootReadProvider::class]);

        $failed = $this->failed($this->failure());

        $this->assertCount(1, $failed, implode("\n", $failed));
        $this->assertStringContainsString('cs13.gate.enabled is declared live, but `cs13.gate.enabled` is read during boot in '.Cs13GateBootReadProvider::class.'::boot', $failed[0]);
    }
}
