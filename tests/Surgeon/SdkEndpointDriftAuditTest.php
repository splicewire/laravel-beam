<?php

namespace Splicewire\Beam\Tests\Surgeon;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\TestCase;
use Rushing\Surgeon\Operation\FixableFinding;
use Splicewire\Beam\Surgeon\SdkEndpointDriftAudit;

/**
 * The dogfood case (ADR-0124): a Saloon SDK request's `resolveEndpoint()` literal drifted from the
 * host's real route — the class returned `/api/v1/compositions/{id}/render` after the route moved to
 * `/api/v1/splice/compositions/{id}/render`. This proves {@see SdkEndpointDriftAudit}'s unique-suffix
 * match locates the corrected path and emits an applyable `literal-rewrite` suggestion (the beam POLICY
 * that nominates surgeon's generic literal-rewrite mechanism).
 *
 * Uses in-memory routes and temporary request source files — no installed SDK, booted app, or DB.
 */
class SdkEndpointDriftAuditTest extends TestCase
{
    private function audit(): SdkEndpointDriftAudit
    {
        // requestsDir unused by suggestFor(). The source host is the answer key these drift cases measure against.
        return new SdkEndpointDriftAudit('/nonexistent', ['beam-market'], sourceHost: true);
    }

    public function test_empty_sdk_literals_are_inconclusive(): void
    {
        $findings = $this->audit()->suggestFor([], ['api/v1/things']);

        $this->assertCount(1, $findings);
        $this->assertFalse($findings[0]->finding->conclusive);
        $this->assertSame('pass', $findings[0]->finding->status->value);
        $this->assertSame(SdkEndpointDriftAudit::CHECK, $findings[0]->finding->check);
        $this->assertNull($findings[0]->suggestion);
    }

    public function test_missing_and_empty_request_directories_are_inconclusive_in_both_channels(): void
    {
        $directory = sys_get_temp_dir().'/sdk-endpoint-audit-'.bin2hex(random_bytes(8));
        $previousApplication = Route::getFacadeApplication();
        Route::setFacadeApplication(new Container);
        $router = new Router(new Dispatcher);
        $router->get('api/v1/things', fn () => null);
        Route::swap($router);

        try {
            foreach ([false, true] as $exists) {
                if ($exists) {
                    mkdir($directory);
                }
                $audit = new SdkEndpointDriftAudit($directory, sourceHost: true);
                $suggestions = $audit->suggestOperations();
                $this->assertCount(1, $suggestions);
                $this->assertNull($suggestions[0]->suggestion);
                foreach ([$audit->run(), [$suggestions[0]->finding]] as $findings) {
                    $this->assertCount(1, $findings);
                    $this->assertFalse($findings[0]->conclusive);
                    $this->assertSame('pass', $findings[0]->status->value);
                    $this->assertSame(SdkEndpointDriftAudit::CHECK, $findings[0]->check);
                }
            }

            file_put_contents($directory.'/ListThings.php', <<<'PHP'
            <?php
            class ListThings {
                public function resolveEndpoint(): string {
                    return '/api/v1/things';
                }
            }
            PHP);
            $this->assertSame([], $audit->run());
            $this->assertSame([], $audit->suggestOperations());

            $router->setRoutes(new RouteCollection);
            $router->get('api/v1/renamed/things', fn () => null);
            $suggestions = $audit->suggestOperations();
            $this->assertCount(1, $suggestions);
            $this->assertNotNull($suggestions[0]->suggestion);
            foreach ([$audit->run(), [$suggestions[0]->finding]] as $findings) {
                $this->assertCount(1, $findings);
                $this->assertTrue($findings[0]->conclusive);
                $this->assertSame('fail', $findings[0]->status->value);
            }
        } finally {
            Route::clearResolvedInstance('router');
            Route::setFacadeApplication($previousApplication);
            if (is_file($directory.'/ListThings.php')) {
                unlink($directory.'/ListThings.php');
            }
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    }

    public function test_it_corrects_a_drifted_endpoint_by_unique_suffix_match(): void
    {
        $literals = [[
            'file' => '/pkg/src/Requests/Compositions/TriggerRender.php',
            'literal' => '/api/v1/compositions/{$this->id}/render',
        ]];
        $routes = [
            'api/v1/splice/compositions/{id}/render',
            'api/v1/silos/{silo}',
        ];

        $findings = $this->audit()->suggestFor($literals, $routes);

        $this->assertCount(1, $findings);
        /** @var FixableFinding $finding */
        $finding = $findings[0];

        $this->assertTrue($finding->isFixable());
        $this->assertSame('fail', $finding->finding->status->value);
        $this->assertSame('sdk.endpoint-drift', $finding->finding->check);

        $this->assertNotNull($finding->suggestion);
        $this->assertSame('literal-rewrite', $finding->suggestion->kind);
        // The interpolation token is preserved in the corrected literal, not route-style {id}.
        $this->assertSame('/api/v1/compositions/{$this->id}/render', $finding->suggestion->payload['old']);
        $this->assertSame('/api/v1/splice/compositions/{$this->id}/render', $finding->suggestion->payload['new']);
        $this->assertSame($literals[0]['file'], $finding->suggestion->payload['file']);
    }

    public function test_an_exact_route_match_is_not_flagged(): void
    {
        $literals = [[
            'file' => '/pkg/CreateComposition.php',
            'literal' => '/api/v1/splice/compositions',
        ]];
        $routes = ['api/v1/splice/compositions'];

        $this->assertSame([], $this->audit()->suggestFor($literals, $routes));
    }

    public function test_an_ambiguous_suffix_is_advisory_not_auto_fixed(): void
    {
        $literals = [[
            'file' => '/pkg/GetThing.php',
            'literal' => '/api/v1/things/{$this->id}',
        ]];
        // Two real routes share the trailing `things/{id}` segment-run — the audit refuses to guess.
        $routes = [
            'api/v1/splice/things/{id}',
            'api/v1/legacy/things/{id}',
        ];

        $findings = $this->audit()->suggestFor($literals, $routes);

        $this->assertCount(1, $findings);
        $this->assertNull($findings[0]->suggestion);       // no fix, not advisory-kind — a plain Finding
        $this->assertFalse($findings[0]->isFixable());
        $this->assertFalse($findings[0]->isAdvisory());
        $this->assertSame('fail', $findings[0]->finding->status->value);
    }

    public function test_a_concatenation_style_literal_normalizes_and_matches(): void
    {
        // SDK expresses the param via PHP string concatenation, not interpolation. It must normalize to
        // `/api/x/{param}/y` and match the real route `api/x/{id}/y` — no false-positive drift.
        $literals = [[
            'file' => '/pkg/GetThing.php',
            'literal' => "/api/x/'.\$this->id.'/y",
        ]];
        $routes = ['api/x/{id}/y'];

        $this->assertSame([], $this->audit()->suggestFor($literals, $routes));
    }

    public function test_an_admin_prefix_literal_matches_an_admin_route(): void
    {
        // Route-set coverage: admin (`/api/admin/*`) surfaces are collected too, so an admin SDK
        // endpoint (here a trailing-concat param) matches rather than mismatching by absence.
        $literals = [[
            'file' => '/pkg/Tenants/ShowTenant.php',
            'literal' => "/api/admin/tenants/'.\$this->id",
        ]];
        $routes = ['api/admin/tenants/{tenant}'];

        $this->assertSame([], $this->audit()->suggestFor($literals, $routes));
    }

    /**
     * A host that CONSUMES this API over HTTP is not measured, it is excused — with prose saying so.
     *
     * Measured 2026-09-03 (map-drain 218): `splicewire/laravel-connector` is generated from the flagship's
     * OpenAPI spec, and ten other roots install it as a client. Booted routers, same audit: the flagship
     * 534 routes under `api/v1` → 0 findings; audiostud, fable, numero, standwell, stephenrushing,
     * thingsontv, entreport, calcucrypt, splicewire and both starters → 0 under `api/v1`, 56 of 56
     * literals flagged. 560 fabricated ERRORs estate-wide, all of them the audit noticing that a client
     * is not a server — a fact about the host, which AGENTS.md says must not throw.
     */
    public function test_a_host_that_serves_none_of_the_sdk_surface_is_inconclusive_not_failed(): void
    {
        $literals = [
            ['file' => '/pkg/CreateComposition.php', 'literal' => '/api/v1/splice/compositions'],
            ['file' => '/pkg/ListThread.php', 'literal' => '/api/v1/threads'],
        ];
        // audiostud's real route table, in miniature: 0 routes under any prefix the SDK addresses. The
        // lone `api/`-rooted route is an INBOUND webhook, which is why the prefix test takes two segments.
        $routes = ['api/splicewire/webhook', 'dashboard', 'login'];

        $findings = $this->audit()->suggestFor($literals, $routes);

        $this->assertCount(1, $findings);                              // one, not one-per-literal
        $this->assertSame('pass', $findings[0]->finding->status->value);
        $this->assertFalse($findings[0]->finding->conclusive);
        $this->assertNull($findings[0]->suggestion);
        $this->assertStringContainsString('api/v1', $findings[0]->finding->detail);
    }

    /** The discrimination half: a host that DOES serve the surface still Fails on a real drift. */
    public function test_a_host_that_serves_the_surface_still_fails_on_drift(): void
    {
        $literals = [[
            'file' => '/pkg/src/Requests/Compositions/TriggerRender.php',
            'literal' => '/api/v1/compositions/{$this->id}/render',
        ]];
        $routes = ['api/v1/splice/compositions/{id}/render'];

        $findings = $this->audit()->suggestFor($literals, $routes);

        $this->assertCount(1, $findings);
        $this->assertSame('fail', $findings[0]->finding->status->value);
        $this->assertTrue($findings[0]->finding->conclusive);
    }

    /**
     * A host serving a SLICE of the SDK's prefixes is measured only on that slice.
     *
     * Measured 2026-09-24 (ux-demo-convergence G1-TOWER-INSTALLER-RERUN): the tower starter mounts
     * `api/device/{code,token}` (two SDK endpoints) plus `api/v1/capabilities` (no SDK endpoint), and has a
     * web `login` page that is a suffix candidate for the SDK's `/api/v1/login`. The prefix-only gate read
     * that as "serves the SDK surface" and failed all 55 flagship-only literals.
     */
    public function test_a_host_serving_a_slice_is_measured_only_on_the_prefixes_it_serves(): void
    {
        $literals = [
            ['file' => '/pkg/RequestDeviceCode.php', 'literal' => '/api/device/code'],
            ['file' => '/pkg/RequestDeviceToken.php', 'literal' => '/api/device/token'],
            ['file' => '/pkg/CreateLogin.php', 'literal' => '/api/v1/login'],
            ['file' => '/pkg/CreateIdea.php', 'literal' => '/api/v1/studio/ideas'],
            ['file' => '/pkg/ReportHeartbeat.php', 'literal' => '/api/beam-market/reporting/heartbeat'],
        ];
        $routes = ['api/device/code', 'api/device/token', 'api/v1/capabilities', 'login', 'passkeys/login', 'api/user'];

        $findings = $this->audit()->suggestFor($literals, $routes);

        $this->assertCount(1, $findings);
        $this->assertSame('pass', $findings[0]->finding->status->value);
        $this->assertFalse($findings[0]->finding->conclusive);
        $this->assertStringContainsString('api/v1/login, api/v1/studio, api/beam-market/reporting', $findings[0]->finding->detail);
        $this->assertStringContainsString('3 endpoint literal(s)', $findings[0]->finding->detail);
    }

    public function test_login_and_accounts_do_not_arm_an_absent_studio_family(): void
    {
        $literals = [
            ['file' => '/pkg/Login.php', 'literal' => '/api/v1/login'],
            ['file' => '/pkg/Tokens.php', 'literal' => '/api/v1/beam/accounts/tokens'],
            ['file' => '/pkg/Ideas.php', 'literal' => '/api/v1/studio/ideas'],
        ];

        $findings = $this->audit()->suggestFor($literals, ['api/v1/login', 'api/v1/beam/accounts/tokens']);

        $this->assertCount(1, $findings);
        $this->assertSame('pass', $findings[0]->finding->status->value);
        $this->assertFalse($findings[0]->finding->conclusive);
        $this->assertNull($findings[0]->suggestion);
        $this->assertStringContainsString('api/v1/studio', $findings[0]->finding->detail);
        $this->assertStringContainsString('1 endpoint literal(s)', $findings[0]->finding->detail);
    }

    public function test_package_mount_measures_drift_only_within_its_served_family(): void
    {
        $literals = [
            ['file' => '/pkg/Heartbeat.php', 'literal' => '/api/example-package/reporting/heartbeat'],
            ['file' => '/pkg/Usage.php', 'literal' => '/api/example-package/reporting/usage'],
            ['file' => '/pkg/Orders.php', 'literal' => '/api/example-package/orders'],
        ];
        $routes = ['api/example-package/reporting/heartbeat', 'api/example-package/reporting/usages'];

        $previousContainer = Container::getInstance();
        $container = new Container;
        $container->instance('config', new Repository([
            'beam' => ['client' => ['surgeon' => ['sdk_package_mounts' => ['example-package']]]],
        ]));
        Container::setInstance($container);
        try {
            $audit = SdkEndpointDriftAudit::forClientPackage('/nonexistent');
        } finally {
            Container::setInstance($previousContainer);
        }
        $findings = $audit->suggestFor($literals, $routes);

        $this->assertCount(2, $findings);
        $this->assertSame('pass', $findings[0]->finding->status->value);
        $this->assertFalse($findings[0]->finding->conclusive);
        $this->assertStringContainsString('api/example-package/orders', $findings[0]->finding->detail);
        $this->assertSame('fail', $findings[1]->finding->status->value);
        $this->assertStringContainsString('/api/example-package/reporting/usage ', $findings[1]->finding->detail);
    }

    /** The discrimination half of the slice gate: a drift inside a served prefix still Fails. */
    public function test_a_drift_inside_a_served_prefix_still_fails_beside_the_unserved_slice(): void
    {
        $literals = [
            ['file' => '/pkg/RequestDeviceCode.php', 'literal' => '/api/device/code'],
            ['file' => '/pkg/RequestDeviceToken.php', 'literal' => '/api/device/token'],
            ['file' => '/pkg/CreateIdea.php', 'literal' => '/api/v1/studio/ideas'],
        ];
        $routes = ['api/device/code', 'api/device/tokens'];

        $findings = $this->audit()->suggestFor($literals, $routes);

        $this->assertCount(2, $findings);
        $this->assertFalse($findings[0]->finding->conclusive);
        $this->assertSame('fail', $findings[1]->finding->status->value);
        $this->assertTrue($findings[1]->finding->conclusive);
        $this->assertStringContainsString('/api/device/token ', $findings[1]->finding->detail);
    }

    /**
     * Measured 2026-11-25 (launch 225, class A): the fresh tower starter read 13 ERRORs. Every one of them
     * sits in a family tower serves a slice of, and the context-scopes pair is the marquee shape exactly.
     * A host that has not declared itself the SDK's source is not measured, and the prose names the flag.
     */
    public function test_a_partial_server_that_is_not_the_sdk_source_host_is_inconclusive_naming_the_flag(): void
    {
        $literals = [
            ['file' => '/pkg/ListContextScopes.php', 'literal' => '/api/v1/context-scopes'],
            ['file' => '/pkg/GetContextScope.php', 'literal' => '/api/v1/context-scopes/{$this->id}'],
            ['file' => '/pkg/ListFragments.php', 'literal' => '/api/v1/fragments'],
            ['file' => '/pkg/SearchFragments.php', 'literal' => '/api/v1/fragments/search'],
            ['file' => '/pkg/ExportComposition.php', 'literal' => '/api/v1/splice/compositions/{$this->id}/export'],
            ['file' => '/pkg/RequestDeviceCode.php', 'literal' => '/api/device/code'],
        ];
        $routes = [
            'api/v1/splice/compositions/context-scopes',
            'api/v1/splice/compositions/context-scopes/{scope}/silos',
            'api/v1/splice/compositions/{composition}/render',
            'api/v1/fragments/search',
            'api/v1/fragments/attach',
            'api/device/code',
        ];

        $findings = (new SdkEndpointDriftAudit('/nonexistent', ['beam-market']))->suggestFor($literals, $routes);

        $this->assertCount(1, $findings);
        $this->assertSame('pass', $findings[0]->finding->status->value);
        $this->assertFalse($findings[0]->finding->conclusive);
        $this->assertNull($findings[0]->suggestion);
        $this->assertStringContainsString('beam.client.surgeon.sdk_source_host', $findings[0]->finding->detail);
        $this->assertStringContainsString('6 endpoint literal(s)', $findings[0]->finding->detail);

        // The same table at the declared source host: the marquee-shaped rename still fails, with its fix.
        $source = (new SdkEndpointDriftAudit('/nonexistent', ['beam-market'], sourceHost: true))->suggestFor($literals, $routes);
        $failed = array_values(array_filter($source, fn ($f) => $f->finding->status->value === 'fail'));
        $this->assertNotEmpty($failed);
        $this->assertTrue($failed[0]->isFixable());
        $this->assertSame('/api/v1/splice/compositions/context-scopes', $failed[0]->suggestion->payload['new']);
    }

    /** Package-mount literals are measured without the flag: the installing host serves that API itself. */
    public function test_package_mount_literals_are_measured_beside_the_unmeasured_connector_literals(): void
    {
        $literals = [
            ['file' => '/pkg/Heartbeat.php', 'literal' => '/api/beam-market/reporting/heartbeat'],
            ['file' => '/pkg/Usage.php', 'literal' => '/api/beam-market/reporting/usage'],
            ['file' => '/pkg/ListThreads.php', 'literal' => '/api/v1/threads'],
        ];
        $routes = ['api/beam-market/reporting/heartbeat', 'api/beam-market/reporting/usages'];

        $findings = (new SdkEndpointDriftAudit('/nonexistent', ['beam-market']))->suggestFor($literals, $routes);

        $this->assertCount(2, $findings);
        $this->assertFalse($findings[0]->finding->conclusive);
        $this->assertStringContainsString('1 endpoint literal(s) outside a package mount', $findings[0]->finding->detail);
        $this->assertSame('fail', $findings[1]->finding->status->value);
        $this->assertStringContainsString('/api/beam-market/reporting/usage ', $findings[1]->finding->detail);
    }

    public function test_it_extracts_concatenation_style_endpoint_literals_from_source(): void
    {
        $mid = <<<'PHP'
        <?php
        class ListChildTenants extends Request
        {
            public function resolveEndpoint(): string
            {
                return '/api/admin/tenants/'.$this->brokerId.'/children';
            }
        }
        PHP;
        $trailing = <<<'PHP'
        <?php
        class ShowTenant extends Request
        {
            public function resolveEndpoint(): string
            {
                return '/api/admin/tenants/'.$this->id;
            }
        }
        PHP;

        $this->assertSame(
            "/api/admin/tenants/'.\$this->brokerId.'/children",
            $this->audit()->extractEndpointLiteral($mid),
        );
        $this->assertSame(
            "/api/admin/tenants/'.\$this->id",
            $this->audit()->extractEndpointLiteral($trailing),
        );
    }

    public function test_it_extracts_interpolated_endpoint_literals_from_source(): void
    {
        $source = <<<'PHP'
        <?php
        class TriggerRender extends Request
        {
            public function resolveEndpoint(): string
            {
                return "/api/v1/compositions/{$this->id}/render";
            }
        }
        PHP;

        $this->assertSame(
            '/api/v1/compositions/{$this->id}/render',
            $this->audit()->extractEndpointLiteral($source),
        );
    }
}
