<?php

namespace Splicewire\Beam\Tests\Doctor;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Rushing\Doctor\DoctorStatus;
use Rushing\LaravelDataSchemasScribe\Attributes\RequestFromData;
use Splicewire\Beam\Doctor\UngatedWriteAudit;
use Splicewire\Beam\Http\UngatedWrites;
use Splicewire\Beam\Tests\TestCase;

/**
 * app-walkthrough APP-08 (APP-11): a hand-written write route has no `ability:` slot, so nothing declares who may call
 * it unless the route or the handler does. `http.ungated-write` names every POST/PUT/PATCH/DELETE route with no gate:
 * no named permission `can:`/`require.*` middleware, no scope authorization call in its handler (comments do not count),
 * and no scope-checking `authorize()` on its request Data or FormRequest. Entitlements alone carry no scope. Particle
 * routes (their ops declare `ability:`) and an explicit list of framework
 * namespaces are out of scope. A route with no authentication middleware at all is a PUBLIC door.
 */
class UngatedWriteAuditTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::post('fixture/open', [UngatedWriteFixtureController::class, 'open'])->middleware('auth');
        Route::post('fixture/can', [UngatedWriteFixtureController::class, 'open'])->middleware(['auth', 'can:billing.manage']);
        Route::post('fixture/entitlement-middleware', [UngatedWriteFixtureController::class, 'open'])
            ->middleware(['auth', 'can:entitlement:os.operate']);
        Route::post('fixture/entitlement-prefix-mismatch', [UngatedWriteFixtureController::class, 'open'])
            ->middleware(['auth', 'can:entitlement']);
        Route::post('fixture/dynamic-authorization', [UngatedWriteFixtureController::class, 'checksDynamicAuthorization'])
            ->middleware('auth');
        Route::post('fixture/entitlement-handler', [UngatedWriteFixtureController::class, 'checksEntitlement'])->middleware('auth');
        Route::post('fixture/carried', [UngatedWriteFixtureController::class, 'checksCarried'])->middleware('auth');
        Route::post('fixture/data-entitlement', [UngatedWriteFixtureController::class, 'dataEntitlement'])->middleware('auth');
        Route::post('fixture/data-entitlement-method-chain', [UngatedWriteFixtureController::class, 'dataEntitlementMethodChain'])->middleware('auth');
        Route::post('fixture/in-handler', [UngatedWriteFixtureController::class, 'checksInHandler'])->middleware('auth');
        Route::post('fixture/data-authorize', [UngatedWriteFixtureController::class, 'dataAuthorizes'])->middleware('auth');
        Route::post('fixture/public', [UngatedWriteFixtureController::class, 'open']);
        Route::post('fixture/untyped', [UngatedWriteFixtureController::class, 'untyped'])->middleware('auth');
        Route::post('fixture/commented', [UngatedWriteFixtureController::class, 'commentedGate'])->middleware('auth');
        Route::post('fixture/form-request', [UngatedWriteFixtureController::class, 'formRequest'])->middleware('auth');
        Route::post('fixture/form-request-entitlement-method-chain', [UngatedWriteFixtureController::class, 'formRequestEntitlementMethodChain'])->middleware('auth');
        Route::post('fixture/form-request-open', [UngatedWriteFixtureController::class, 'openFormRequest'])->middleware('auth');
        Route::post('fixture/session-only', [UngatedWriteFixtureController::class, 'untyped'])
            ->middleware(\Illuminate\Session\Middleware\AuthenticateSession::class);
        Route::post('fixture/invokable', UngatedWriteInvokableController::class)->middleware('auth');
        Route::post('fixture/closure', fn () => 'ok')->middleware('auth:sanctum');
        Route::post('fixture/framework', \Illuminate\Routing\RedirectController::class);
        Route::post('fixture/particle', [\Splicewire\Beam\Http\Particle\ParticleController::class, 'store']);
        Route::get('fixture/read', [UngatedWriteFixtureController::class, 'open'])->middleware('auth');
        Route::getRoutes()->refreshNameLookups();
    }

    public function test_it_names_each_trio_write_with_no_gate_and_says_which_are_public(): void
    {
        $found = app(UngatedWrites::class)->find();

        $this->assertSame([
            'POST fixture/closure',
            'POST fixture/commented',
            'POST fixture/data-entitlement',
            'POST fixture/data-entitlement-method-chain',
            'POST fixture/entitlement-handler',
            'POST fixture/entitlement-middleware',
            'POST fixture/form-request-entitlement-method-chain',
            'POST fixture/form-request-open',
            'POST fixture/invokable',
            'POST fixture/open',
            'POST fixture/public',
            'POST fixture/session-only',
            'POST fixture/untyped',
        ], array_keys($found));
        $this->assertArrayNotHasKey('POST fixture/can', $found, 'A named permission gate remains a gate.');
        $this->assertArrayNotHasKey('POST fixture/entitlement-prefix-mismatch', $found, 'A non-matching entitlement middleware name remains a gate.');
        $this->assertArrayNotHasKey('POST fixture/dynamic-authorization', $found, 'A dynamic ability check remains a gate.');
        $this->assertFalse($found['POST fixture/open']['public']);
        $this->assertTrue($found['POST fixture/public']['public']);
        // AuthenticateSession re-checks a session; it authenticates nobody.
        $this->assertTrue($found['POST fixture/session-only']['public']);
        $this->assertStringContainsString('UngatedWriteFixtureController@open', $found['POST fixture/open']['handler']);
        $this->assertStringContainsString('UngatedWriteInvokableController@__invoke', $found['POST fixture/invokable']['handler']);
        $this->assertStringStartsWith('Closure ', $found['POST fixture/closure']['handler']);
    }

    public function test_the_doctor_warns_with_the_routes_and_passes_at_zero(): void
    {
        $findings = app(UngatedWriteAudit::class)->run();

        $this->assertSame(DoctorStatus::Warn, $findings[0]->status);
        $this->assertStringContainsString('POST fixture/open', $findings[0]->detail);
        $this->assertSame(UngatedWriteAudit::CHECK, $findings[0]->check);
    }
}

class UngatedWriteFixtureData {}

class UngatedWriteEntitlementMethodChainData
{
    public static function authorize(): bool
    {
        return Gate::forUser(auth()->user())->allows('entitlement:os.operate');
    }
}

class UngatedWriteEntitlementData
{
    public static function authorize(): bool
    {
        return Gate::allows('entitlement:os.operate');
    }
}

class UngatedWriteAuthorizingData
{
    public static function authorize(): bool
    {
        return (bool) auth()->user()?->can('billing.manage');
    }
}

class UngatedWriteFixtureController
{
    #[RequestFromData(UngatedWriteFixtureData::class)]
    public function open(): string
    {
        return 'ok';
    }

    #[RequestFromData(UngatedWriteFixtureData::class)]
    public function checksInHandler(): string
    {
        Gate::authorize('billing.manage');

        return 'ok';
    }

    public function checksEntitlement(): string
    {
        Gate::authorize('entitlement:os.operate');

        return 'ok';
    }

    public function checksCarried(): string
    {
        $this->authorizeCarried('credential:read');

        return 'ok';
    }

    public function checksDynamicAuthorization(): string
    {
        Gate::authorize((string) config('test.authorization_ability'));

        return 'ok';
    }

    #[RequestFromData(UngatedWriteEntitlementData::class)]
    public function dataEntitlement(): string
    {
        return 'ok';
    }

    #[RequestFromData(UngatedWriteEntitlementMethodChainData::class)]
    public function dataEntitlementMethodChain(): string
    {
        return 'ok';
    }

    #[RequestFromData(UngatedWriteAuthorizingData::class)]
    public function dataAuthorizes(): string
    {
        return 'ok';
    }

    public function untyped(): string
    {
        return 'ok';
    }

    public function commentedGate(): string
    {
        // Gate::authorize('billing.manage') was here once.
        /* $this->authorize('update'); */
        return 'ok';
    }

    public function formRequest(UngatedWriteFixtureRequest $request): string
    {
        return 'ok';
    }

    public function formRequestEntitlementMethodChain(UngatedWriteEntitlementMethodChainRequest $request): string
    {
        return 'ok';
    }

    public function openFormRequest(UngatedWriteOpenRequest $request): string
    {
        return 'ok';
    }
}

class UngatedWriteFixtureRequest extends \Illuminate\Foundation\Http\FormRequest
{
    public function authorize(): bool
    {
        return false;
    }
}

/** review-r1 (a): an authorize() that only returns true gates nothing. */
class UngatedWriteOpenRequest extends \Illuminate\Foundation\Http\FormRequest
{
    public function authorize(): bool
    {
        return true;
    }
}

class UngatedWriteEntitlementMethodChainRequest extends \Illuminate\Foundation\Http\FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('entitlement:os.operate');
    }
}

class UngatedWriteInvokableController
{
    public function __invoke(): string
    {
        return 'ok';
    }
}
