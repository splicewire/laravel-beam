<?php

namespace Splicewire\Beam\Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;
use Rushing\Doctor\AuditError;
use Rushing\Doctor\DoctorStatus;
use Rushing\Doctor\Finding;
use Splicewire\Beam\Console\BeamDoctorCommand;
use Splicewire\Beam\Doctor\BeamDependencyContractAudit;
use Splicewire\Beam\Doctor\BeamDoctorManifest;
use Splicewire\Beam\Doctor\BeamManifestAudit;
use Splicewire\Beam\Doctor\ConfigFacadeReferenceAudit;
use Splicewire\Beam\Doctor\FlowDoctorAudit;
use Splicewire\Beam\Doctor\FrameManifestAudit;
use Splicewire\Beam\Doctor\IntakeDoorAudit;
use Splicewire\Beam\Doctor\MarqueeGateAudit;
use Splicewire\Beam\Doctor\McpIsolationAudit;
use Splicewire\Beam\Doctor\SchemaDoorAudit;
use Splicewire\Beam\Doctor\SchemaRoundTripAudit;
use Splicewire\Beam\Doctor\SitemapReadinessAudit;
use Splicewire\Beam\Doctor\StubStaticReferenceAudit;
use Splicewire\Beam\Doctor\Support\FacadeConformanceScope;
use Splicewire\Beam\Doctor\SurgeonWiringAudit;
use Splicewire\Beam\Surgeon\ComposedTableConfigAudit;
use Splicewire\Beam\Surgeon\ParticleWriteBypassAudit;
use Splicewire\Beam\Surgeon\TablePrefixBypassAudit;
use Splicewire\Beam\Tests\Doctor\Fixtures\TailSentinelAudit;
use Splicewire\Beam\Tests\Doctor\IntakeDoorAuditTest;
use Splicewire\Beam\Tests\Doctor\SchemaDoorAuditTest;

class BeamDoctorCommandTest extends TestCase
{
    private string $fixtureBase;

    protected function tearDown(): void
    {
        if (isset($this->fixtureBase) && is_dir($this->fixtureBase)) {
            @unlink($this->fixtureBase.'/composer.json');
            @unlink($this->fixtureBase.'/composer.lock');
            @unlink($this->fixtureBase.'/BEAM.md');
            @rmdir($this->fixtureBase);
        }

        parent::tearDown();
    }

    /**
     * Point the app base path at a temp dir holding a fixture composer.json + composer.lock,
     * so the command reads a controlled contract rather than the real project's. Writes a valid
     * BEAM.md by default (the manifest is a gate) unless $withManifest is false.
     *
     * @param  array<string, mixed>  $composerJson
     * @param  array<string, mixed>|null  $composerLock
     */
    private function pointBaseAt(array $composerJson, ?array $composerLock, bool $withManifest = true): void
    {
        $this->fixtureBase = sys_get_temp_dir().'/beam-doctor-'.uniqid();
        @mkdir($this->fixtureBase, 0777, true);

        file_put_contents($this->fixtureBase.'/composer.json', json_encode($composerJson));
        if ($composerLock !== null) {
            file_put_contents($this->fixtureBase.'/composer.lock', json_encode($composerLock));
        }
        if ($withManifest) {
            file_put_contents(
                $this->fixtureBase.'/BEAM.md',
                "---\nsatellite: fixture\nvariant: inertia-react\n---\n# Fixture\n",
            );
        }

        $this->app->setBasePath($this->fixtureBase);
    }

    // ---- Command integration (render + exit path) ----------------------------------

    public function test_command_is_registered(): void
    {
        $this->assertArrayHasKey('splicewire:beam:doctor', $this->app[Kernel::class]->all());
    }

    public function test_command_succeeds_on_a_clean_git_resolved_contract(): void
    {
        $this->pointBaseAt(
            ['minimum-stability' => 'dev', 'prefer-stable' => true],
            ['packages' => [['name' => 'vendor/pkg', 'dist' => ['type' => 'zip']]], 'packages-dev' => []],
        );

        $this->artisan('splicewire:beam:doctor')->assertExitCode(BeamDoctorCommand::SUCCESS);
    }

    public function test_command_fails_when_lock_has_a_path_package(): void
    {
        $this->pointBaseAt(
            [],
            ['packages' => [['name' => 'vendor/local', 'dist' => ['type' => 'path'], 'source' => ['type' => 'path']]], 'packages-dev' => []],
        );

        $this->artisan('splicewire:beam:doctor')->assertExitCode(BeamDoctorCommand::FAILURE);
    }

    public function test_command_succeeds_when_only_advisories_are_present(): void
    {
        // A dev-main pin with no stability flags trips only the advisory WARN — exit stays SUCCESS.
        $this->pointBaseAt(
            ['require' => ['some/pkg' => 'dev-main']],
            ['packages' => [], 'packages-dev' => []],
        );

        $this->artisan('splicewire:beam:doctor')->assertExitCode(BeamDoctorCommand::SUCCESS);
    }

    public function test_command_fails_when_the_beam_manifest_is_absent(): void
    {
        // The BEAM.md self-description is a gate (relocated from the satellite doctor): a beam site
        // with no manifest is not conformant.
        $this->pointBaseAt(
            ['minimum-stability' => 'dev', 'prefer-stable' => true],
            ['packages' => [], 'packages-dev' => []],
            withManifest: false,
        );

        $this->artisan('splicewire:beam:doctor')
            ->expectsOutputToContain('BEAM.md is missing')
            ->assertExitCode(BeamDoctorCommand::FAILURE);
    }

    public function test_a_legacy_satellite_md_no_longer_satisfies_the_manifest_gate(): void
    {
        // The SATELLITE.md → BEAM.md rename has contracted: a base carrying only the legacy file
        // is a base with no manifest.
        $this->pointBaseAt(
            ['minimum-stability' => 'dev', 'prefer-stable' => true],
            ['packages' => [], 'packages-dev' => []],
            withManifest: false,
        );
        file_put_contents(
            $this->fixtureBase.'/SATELLITE.md',
            "---\nsatellite: fixture\nvariant: inertia-react\n---\n# Legacy\n",
        );

        $this->artisan('splicewire:beam:doctor')
            ->expectsOutputToContain('BEAM.md is missing')
            ->assertExitCode(BeamDoctorCommand::FAILURE);
    }

    // ---- The facade-conformance regime (beam-facade tickets 10 + 19) ---------------

    /**
     * All five registered, all advisory, and — because ticket 18 deleted `StaticBridgeAudit` along with
     * the bridge itself — this registration is what keeps the estate from ever being without a facade
     * signal. That sequencing is the whole reason ticket 10 §6 placed 19 immediately after the cutover.
     *
     * The surgeon-side three ride the same `interface_exists(SuggestsOperations::class)` guard every
     * other surgeon audit here uses; this suite has surgeon installed, so all five are present.
     */
    public function test_the_five_facade_conformance_audits_are_registered_advisory(): void
    {
        $registrations = [];

        foreach ($this->app->make(BeamDoctorManifest::class)->registrations() as $registration) {
            $registrations[$registration->audit] = $registration;
        }

        foreach ([
            StubStaticReferenceAudit::class,
            ConfigFacadeReferenceAudit::class,
            ParticleWriteBypassAudit::class,
            ComposedTableConfigAudit::class,
            TablePrefixBypassAudit::class,
        ] as $audit) {
            $this->assertArrayHasKey($audit, $registrations, "{$audit} is not registered in the doctor manifest.");
            // Advisory, all five. Exactly one audit in the estate gates (UndescribedRegistryAudit), and
            // ticket 10 §5 measured 238 naive flags across 16 repos on day one — which is how a gating
            // check gets its floor bumped and then deleted.
            $this->assertFalse($registrations[$audit]->gate, "{$audit} must be advisory, not a gate.");
            $this->assertSame('splicewire/laravel-beam', $registrations[$audit]->package);
        }
    }

    /**
     * browser-journeys 11: the flow catalog join registers as a GATE (a live flow at an unregistered
     * route, or a BEAM.md key no installed package declares, is a catalog↔host disagreement with a host
     * remedy). It rides the aggregated consumer tail, not a hardcoded head, because every input it needs
     * — the catalog, the gates, the manifest, the installed packages — is container- or statically
     * resolvable, unlike the head audits the command feeds by hand.
     */
    public function test_flow_doctor_audit_is_registered_as_a_gate(): void
    {
        $registrations = [];

        foreach ($this->app->make(BeamDoctorManifest::class)->registrations() as $registration) {
            $registrations[$registration->audit] = $registration;
        }

        $this->assertArrayHasKey(FlowDoctorAudit::class, $registrations, 'FlowDoctorAudit is not registered in the doctor manifest.');
        $this->assertTrue($registrations[FlowDoctorAudit::class]->gate, 'FlowDoctorAudit must register as a gate.');
        $this->assertSame('splicewire/laravel-beam', $registrations[FlowDoctorAudit::class]->package);
    }

    /** The bridge is gone, so nothing may still be registering a check that only knew how to look for it. */
    public function test_the_deleted_static_bridge_audit_is_not_registered(): void
    {
        $audits = array_map(
            fn ($registration): string => $registration->audit,
            $this->app->make(BeamDoctorManifest::class)->registrations(),
        );

        $this->assertNotContains('Splicewire\Beam\Doctor\StaticBridgeAudit', $audits);
    }

    /**
     * A finding from any of the five must never fail the exit code. The command already has this
     * property for advisories in general; this pins it for the regime that arrived with a measured
     * day-one backlog of its own.
     */
    public function test_a_facade_conformance_finding_does_not_fail_the_exit_code(): void
    {
        $this->pointBaseAt(
            ['minimum-stability' => 'dev', 'prefer-stable' => true],
            ['packages' => [], 'packages-dev' => []],
        );

        $this->app->bind(TablePrefixBypassAudit::class, fn () => new class(new FacadeConformanceScope([])) extends TablePrefixBypassAudit
        {
            public function bypasses(): array
            {
                return [[
                    'file' => 'src/Models/BeamUxEntry.php',
                    'line' => 119,
                    'form' => 'protected $table',
                    'table' => 'beam_ux_entries',
                    'stem' => 'ux_entries',
                ]];
            }
        });

        $this->artisan('splicewire:beam:doctor')
            ->expectsOutputToContain('beam_ux_entries')
            ->assertExitCode(BeamDoctorCommand::SUCCESS);
    }

    // ---- BeamDependencyContractAudit (the hard gate) -------------------------------

    public function test_dependency_audit_fails_on_a_path_package_in_the_lock(): void
    {
        $findings = (new BeamDependencyContractAudit)->run(
            [],
            ['packages' => [['name' => 'vendor/local', 'source' => ['type' => 'path']]], 'packages-dev' => []],
        );

        $lockFinding = $this->finding($findings, 'lock path-free');
        $this->assertSame(DoctorStatus::Fail, $lockFinding->status);
        $this->assertStringContainsString('vendor/local', $lockFinding->detail);
    }

    public function test_dependency_audit_fails_on_a_committed_path_repository(): void
    {
        $findings = (new BeamDependencyContractAudit)->run(
            ['repositories' => [['type' => 'path', 'url' => '../../rushing/laravel-doctor']]],
            ['packages' => [], 'packages-dev' => []],
        );

        $repoFinding = $this->finding($findings, 'repos git-resolved');
        $this->assertSame(DoctorStatus::Fail, $repoFinding->status);
    }

    public function test_dependency_audit_passes_on_a_clean_git_resolved_lock(): void
    {
        $findings = (new BeamDependencyContractAudit)->run(
            ['repositories' => [['type' => 'git', 'url' => 'https://example.test/pkg.git']]],
            ['packages' => [['name' => 'vendor/pkg', 'dist' => ['type' => 'zip']]], 'packages-dev' => []],
        );

        $this->assertSame(DoctorStatus::Pass, $this->finding($findings, 'lock path-free')->status);
        $this->assertSame(DoctorStatus::Pass, $this->finding($findings, 'repos git-resolved')->status);
    }

    public function test_dependency_audit_warns_when_lock_is_missing(): void
    {
        $findings = (new BeamDependencyContractAudit)->run([], null);

        $this->assertSame(DoctorStatus::Warn, $this->finding($findings, 'lock path-free')->status);
    }

    public function test_dependency_audit_warns_on_dev_main_pin_without_stability_flags(): void
    {
        $findings = (new BeamDependencyContractAudit)->run(
            ['require' => ['some/pkg' => 'dev-main']],
            ['packages' => [], 'packages-dev' => []],
        );

        $this->assertSame(DoctorStatus::Warn, $this->finding($findings, 'stability configured')->status);
    }

    // ---- Advisory audits: PASS/skip when the optional rung is absent ----------------

    public function test_schema_round_trip_audit_passes_and_skips_when_data_schemas_absent(): void
    {
        // The testbench env does not install data-schemas; expect a PASS skip note (never FAIL).
        $finding = (new SchemaRoundTripAudit)->run();

        $this->assertNotSame(DoctorStatus::Fail, $finding->status);
        // data-schemas may or may not autoload in the co-dev monorepo; either way it is never a FAIL.
        $this->assertContains($finding->status, [DoctorStatus::Pass]);
    }

    public function test_frame_manifest_audit_passes_and_skips_when_frame_absent(): void
    {
        $finding = (new FrameManifestAudit)->run();

        $this->assertNotSame(DoctorStatus::Fail, $finding->status);
    }

    /**
     * The door check in its majority state — no door mounted here, so it skips. Its real cases live in
     * {@see IntakeDoorAuditTest}; this asserts the command's own wiring,
     * which is the half that changed shape (it is beam-core's first hardcoded audit returning a LIST).
     */
    public function test_intake_door_audit_skips_when_no_door_is_mounted(): void
    {
        $findings = IntakeDoorAudit::forApp($this->app)->run();

        $this->assertCount(1, $findings);
        $this->assertSame(DoctorStatus::Pass, $findings[0]->status);
    }

    /**
     * The schema-door check in the estate's other majority state — this testbench app declares no
     * `data-schemas.base_uri`, and an undeclared authority owes no door (beam-facade ticket 102). Its
     * real cases live in {@see SchemaDoorAuditTest}; what is asserted here is the command's own wiring,
     * including that the audit resolves out of the container the command hands it.
     */
    public function test_schema_door_audit_is_conformant_when_no_authority_is_declared(): void
    {
        $findings = SchemaDoorAudit::forApp($this->app)->run();

        $this->assertCount(1, $findings);
        $this->assertSame(DoctorStatus::Pass, $findings[0]->status);
    }

    // ---- Relocated base/shell audits (moved from the satellite doctor) --------------

    public function test_beam_manifest_audit_passes_with_identity_keys(): void
    {
        $this->assertSame(DoctorStatus::Pass, (new BeamManifestAudit)->run(true, 'numero', 'inertia-react')->status);
    }

    public function test_beam_manifest_audit_fails_when_missing(): void
    {
        $finding = (new BeamManifestAudit)->run(false, null, null);
        $this->assertSame(DoctorStatus::Fail, $finding->status);
        $this->assertStringContainsString('missing', $finding->detail);
    }

    public function test_beam_manifest_audit_fails_when_a_required_key_is_absent(): void
    {
        $finding = (new BeamManifestAudit)->run(true, 'numero', null);
        $this->assertSame(DoctorStatus::Fail, $finding->status);
        $this->assertStringContainsString('variant', $finding->detail);
    }

    public function test_mcp_isolation_audit_passes_when_nothing_registered(): void
    {
        $this->assertSame(DoctorStatus::Pass, (new McpIsolationAudit)->run([])->status);
    }

    public function test_mcp_isolation_audit_fails_on_an_unisolated_registration(): void
    {
        $finding = (new McpIsolationAudit)->run([
            ['source' => '.mcp.json', 'command' => 'npx @playwright/mcp@latest'],
        ]);
        $this->assertSame(DoctorStatus::Fail, $finding->status);
    }

    public function test_mcp_isolation_audit_passes_on_an_isolated_registration(): void
    {
        $finding = (new McpIsolationAudit)->run([
            ['source' => '.mcp.json', 'command' => 'npx @playwright/mcp@latest --isolated'],
        ]);
        $this->assertSame(DoctorStatus::Pass, $finding->status);
    }

    public function test_marquee_gate_audit_passes_when_middleware_is_in_the_web_group(): void
    {
        $mw = 'Rushing\\Marquee\\Middleware\\EnforceSiteMode';
        $finding = (new MarqueeGateAudit)->run([$mw], $mw, true, true);
        $this->assertSame(DoctorStatus::Pass, $finding->status);
    }

    public function test_marquee_gate_audit_fails_when_auto_register_on_but_not_wired(): void
    {
        $mw = 'Rushing\\Marquee\\Middleware\\EnforceSiteMode';
        $finding = (new MarqueeGateAudit)->run([], $mw, true, true);
        $this->assertSame(DoctorStatus::Fail, $finding->status);
    }

    public function test_sitemap_audit_warns_when_disabled(): void
    {
        $this->assertSame(DoctorStatus::Warn, (new SitemapReadinessAudit)->run(false, [])->status);
    }

    public function test_sitemap_audit_passes_when_enabled_and_unshadowed(): void
    {
        $this->assertSame(DoctorStatus::Pass, (new SitemapReadinessAudit)->run(true, [])->status);
    }

    public function test_sitemap_audit_warns_on_a_shadowing_file_and_names_the_current_command(): void
    {
        $finding = (new SitemapReadinessAudit)->run(true, ['public/robots.txt']);

        $this->assertSame(DoctorStatus::Warn, $finding->status);
        $this->assertStringContainsString('public/robots.txt', $finding->detail);
        // The escape hatch was renamed by ADR-0166's relocation (0d5bd7f): the command now lives in
        // laravel-beam-sitemap as `splicewire:beam:sitemap:generate`. A warn that names a command
        // artisan cannot run sends the reader nowhere.
        $this->assertStringContainsString('splicewire:beam:sitemap:generate', $finding->detail);
        $this->assertStringNotContainsString('`splicewire:sitemap:generate`', $finding->detail);
    }

    /**
     * The command must read the key the sitemap arm actually merges. laravel-beam-sitemap merges at
     * `beam.sitemap`; the command read `beam.core.sitemap`, which resolves to null everywhere — so
     * the `enabled` argument was permanently `true` and this branch could not be reached from a
     * host's config at all. Drives the whole command so the wiring, not just the audit, is pinned.
     */
    public function test_sitemap_audit_reads_the_beam_sitemap_config_key_not_beam_core_sitemap(): void
    {
        $this->pointBaseAt(
            ['minimum-stability' => 'dev', 'prefer-stable' => true],
            ['packages' => [], 'packages-dev' => []],
        );

        // beam.core is a declared section since config-sections 13, so setting the dead `beam.core.sitemap` key here would
        // itself fail the coverage gate. The pin holds without it: a command reading that key gets null, so `enabled`
        // is true and the "off" line never prints.
        config()->set('beam.sitemap.enabled', false);

        $this->artisan('splicewire:beam:doctor')
            ->expectsOutputToContain('the sitemap subsystem is off')
            ->assertExitCode(BeamDoctorCommand::SUCCESS);
    }

    public function test_dependency_audit_fails_when_required_marquee_has_no_repo(): void
    {
        $findings = (new BeamDependencyContractAudit)->run(
            ['require' => ['rushing/laravel-marquee' => 'dev-main']],
            ['packages' => [], 'packages-dev' => []],
        );
        $this->assertSame(DoctorStatus::Fail, $this->finding($findings, 'marquee site-mode gate wired')->status);
    }

    public function test_dependency_audit_warns_on_undeclared_first_party_closure(): void
    {
        $findings = (new BeamDependencyContractAudit)->run(
            ['require' => ['splicewire/laravel-beam' => 'dev-main']],
            ['packages' => [], 'packages-dev' => []],
        );
        $this->assertSame(DoctorStatus::Warn, $this->finding($findings, 'first-party closure declared in repositories')->status);
    }

    // ---- SurgeonWiringAudit: catches surgeon's absence itself (beam-surgeon-rollout #01) --

    public function test_surgeon_wiring_audit_warns_and_never_fails_when_the_host_never_required_it(): void
    {
        $this->pointBaseAt(
            ['minimum-stability' => 'dev', 'prefer-stable' => true],
            ['packages' => [], 'packages-dev' => []],
        );

        $this->artisan('splicewire:beam:doctor')
            ->expectsOutputToContain('rushing/laravel-surgeon')
            ->assertExitCode(BeamDoctorCommand::SUCCESS);
    }

    public function test_surgeon_wiring_audit_passes_when_the_host_requires_surgeon(): void
    {
        $this->pointBaseAt(
            ['minimum-stability' => 'dev', 'prefer-stable' => true, 'require' => ['rushing/laravel-surgeon' => '*']],
            ['packages' => [], 'packages-dev' => []],
        );

        $this->artisan('splicewire:beam:doctor')
            ->expectsOutputToContain('discoverable via')
            ->assertExitCode(BeamDoctorCommand::SUCCESS);
    }

    // ---- The head's own guard (beam-facade ticket 90) ------------------------------

    /**
     * The gate head. A throwing gate audit has not verified its subject, so it reports Fail and the
     * exit code goes red through the command's own `$gateFailed` — but the run COMPLETES: the four
     * advisory head audits and the whole consumer tail still report. Before 90 this crashed, taking
     * the guarded runner (ticket 72) down with it because the head runs first.
     */
    public function test_a_throwing_gate_head_audit_reddens_the_run_and_does_not_stop_it(): void
    {
        $this->pointBaseAt(
            ['minimum-stability' => 'dev', 'prefer-stable' => true],
            ['packages' => [], 'packages-dev' => []],
        );
        $this->registerTailSentinel();

        $this->app->bind(MarqueeGateAudit::class, fn () => new class extends MarqueeGateAudit
        {
            public function run(array $webGroup, string $middleware, bool $autoRegister, bool $middlewareExists): Finding
            {
                throw new RuntimeException('marquee audit boom');
            }
        });

        $output = $this->runDoctor(BeamDoctorCommand::FAILURE);

        $this->assertStringContainsString(AuditError::CHECK.' (measured nothing): '.MarqueeGateAudit::class.' threw while running', $output);
        $this->assertStringContainsString('unverified is not passed', $output);
        $this->assertStringContainsString(TailSentinelAudit::CHECK, $output);
    }

    /**
     * The advisory head. An audit that could not run has not found anything, so it must not redden a
     * run on the strength of not knowing — Warn, named, and the exit code stays green.
     */
    public function test_a_throwing_advisory_head_audit_warns_and_the_run_stays_green(): void
    {
        $this->pointBaseAt(
            ['minimum-stability' => 'dev', 'prefer-stable' => true],
            ['packages' => [], 'packages-dev' => []],
        );
        $this->registerTailSentinel();

        $this->app->bind(FrameManifestAudit::class, fn () => new class extends FrameManifestAudit
        {
            public function run(): Finding
            {
                throw new RuntimeException('frame audit boom');
            }
        });

        $output = $this->runDoctor(BeamDoctorCommand::SUCCESS);

        $this->assertStringContainsString(AuditError::CHECK.' (measured nothing): '.FrameManifestAudit::class.' threw while running', $output);
        $this->assertStringContainsString('contributed no findings', $output);
        $this->assertStringContainsString(TailSentinelAudit::CHECK, $output);
    }

    /**
     * The resolution phase, told apart by check-string exactly as the runner tells it apart: a head
     * audit that cannot be constructed is stale WIRING, not stale host state, and an operator reading
     * `audit-errored.resolve` knows which of the two they are looking at without opening the code.
     */
    public function test_a_head_audit_that_cannot_be_constructed_reports_the_resolve_variant(): void
    {
        $this->pointBaseAt(
            ['minimum-stability' => 'dev', 'prefer-stable' => true],
            ['packages' => [], 'packages-dev' => []],
        );

        $this->app->bind(SchemaRoundTripAudit::class, function () {
            throw new RuntimeException('cannot build the round-trip audit');
        });

        $this->artisan('splicewire:beam:doctor')
            ->expectsOutputToContain(AuditError::CHECK_RESOLVE.' (measured nothing): '.SchemaRoundTripAudit::class.' could not be resolved')
            ->assertExitCode(BeamDoctorCommand::SUCCESS);
    }

    /**
     * The pre-audit bail stands (ticket 90 §3): an unreadable composer.json is a refusal to run, not an
     * audit that could not look, so it stays an error line with no finding and never becomes
     * `audit-errored`.
     */
    public function test_the_unreadable_composer_json_bail_is_not_an_audit_error(): void
    {
        $this->fixtureBase = sys_get_temp_dir().'/beam-doctor-'.uniqid();
        @mkdir($this->fixtureBase, 0777, true);
        $this->app->setBasePath($this->fixtureBase);

        $this->artisan('splicewire:beam:doctor')
            ->expectsOutputToContain('No readable composer.json at ')
            ->doesntExpectOutputToContain(AuditError::CHECK)
            ->assertExitCode(BeamDoctorCommand::FAILURE);
    }

    /**
     * Run the doctor and return its output as ONE unwrapped line. `components->error()`/`warn()` wrap at
     * the terminal width with a hanging indent, so an `expectsOutputToContain()` on a sentence inside a
     * long detail matches nothing — the assertion fails on the renderer's line breaks rather than on the
     * text. Collapsing whitespace is what lets a test assert the RULING an operator reads (the closing
     * sentence of an `AuditError` detail) and not just its check-string.
     */
    private function runDoctor(int $expectedExitCode): string
    {
        $this->withoutMockingConsoleOutput();

        $this->assertSame($expectedExitCode, $this->artisan('splicewire:beam:doctor'));

        return (string) preg_replace('/\s+/', ' ', Artisan::output());
    }

    /** A recognisable consumer-tail registration, so "the run completed" is an assertion and not a hope. */
    private function registerTailSentinel(): void
    {
        $this->app->make(BeamDoctorManifest::class)
            ->register('splicewire/laravel-beam', TailSentinelAudit::class, gate: false, order: 999);
    }

    /**
     * @param  list<Finding>  $findings
     */
    private function finding(array $findings, string $check): Finding
    {
        foreach ($findings as $finding) {
            if ($finding->check === $check) {
                return $finding;
            }
        }

        $this->fail("No finding for check '{$check}'.");
    }
}
