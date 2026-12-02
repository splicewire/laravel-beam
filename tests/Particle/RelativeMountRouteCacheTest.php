<?php

namespace Splicewire\Beam\Tests\Particle;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;
use Splicewire\Beam\Discovery\ResourceDiscoveryAutoMounter;
use Splicewire\Beam\Facades\Particle;
use Splicewire\Beam\Http\Particle\ParticleController;
use Splicewire\Beam\Http\Particle\ParticleOperationController;
use Splicewire\Beam\Tests\TestCase;

class RelativeMountRouteCacheTest extends TestCase
{
    public function test_a_relative_mount_has_unique_names_and_does_not_repeat_parent_subsurfaces(): void
    {
        Particle::mount('market-extensions', 'market-extensions')->only(['index', 'show'])->register();

        Particle::relative('sellers', RelativeMountSeller::class, via: 'extensions', routes: function (): void {
            Particle::mount('market-extensions', 'market-extensions')->only(['show'])->register();
        });

        app(ResourceDiscoveryAutoMounter::class)->mount();

        $routes = Route::getRoutes();
        $routes->refreshNameLookups();
        $names = array_map(static fn ($route): ?string => $route->getName(), $routes->getRoutes());
        $named = array_values(array_filter($names));

        $this->assertCount(count(array_unique($named)), $named, 'Every registered route name must be unique.');
        $this->assertNotNull($routes->getByName('sellers.market-extensions.show'));
        $this->assertNull($routes->getByName('sellers.market-extensions.hooks.events'));
        $this->assertSame(1, collect($routes)->filter(
            static fn ($route): bool => str_ends_with($route->uri(), 'market-extensions/hooks/events'),
        )->count());
        $this->assertSame(1, collect($routes)->filter(
            static fn ($route): bool => $route->uri() === 'market-extensions/discovery',
        )->count());
        $this->assertNull($routes->getByName('sellers.market-extensions.discovery'));
    }

    public function test_class_via_defaults_are_serializable_for_route_cache(): void
    {
        Particle::relative('sellers', RelativeMountSeller::class,
            via: RelativeMountSellerScope::class,
            routes: function (): void {
                Particle::mount('market-extensions', 'market-extensions')->only(['show'])->register();
            },
        );

        $relative = collect(Route::getRoutes())->first(
            static fn ($route): bool => $route->defaults[ParticleController::RELATIVE] ?? false,
        );

        $this->assertNotNull($relative);
        $this->assertSame(RelativeMountSellerScope::class, $relative->defaults[ParticleController::VIA]);
        $this->assertSame(
            $relative->defaults,
            unserialize(serialize($relative->defaults)),
            'The defaults used by route:cache must survive serialization.',
        );

        Route::getRoutes()->compile();
    }

    public function test_two_relatives_with_the_same_final_segment_get_distinct_name_prefixes(): void
    {
        foreach (['organizations/{organization}/sellers', 'admin/sellers'] as $uri) {
            Particle::relative($uri, RelativeMountSeller::class, via: 'extensions', routes: function (): void {
                Particle::mount('market-extensions', 'market-extensions')->only(['show'])->register();
            });
        }

        $routes = Route::getRoutes();
        $routes->refreshNameLookups();

        $this->assertNotNull($routes->getByName('organizations.sellers.market-extensions.show'));
        $this->assertNotNull($routes->getByName('admin.sellers.market-extensions.show'));
    }

    public function test_a_relative_only_resource_keeps_discovery_and_hook_catalogs(): void
    {
        Particle::relative('sellers', RelativeMountSeller::class, via: 'extensions', routes: function (): void {
            Particle::mount('market-extensions', 'market-extensions')->only(['show'])->register();
        });

        app(ResourceDiscoveryAutoMounter::class)->mount();

        $routes = collect(Route::getRoutes());
        $this->assertSame(1, $routes->filter(
            static fn ($route): bool => str_ends_with($route->uri(), 'market-extensions/hooks/events'),
        )->count());
        $this->assertSame(1, $routes->filter(
            static fn ($route): bool => str_ends_with($route->uri(), 'market-extensions/discovery'),
        )->count());
    }

    public function test_parent_registered_after_relative_removes_automatic_child_catalogs(): void
    {
        Particle::relative('sellers', RelativeMountSeller::class, via: 'extensions', routes: function (): void {
            Particle::mount('market-extensions', 'market-extensions')->only(['show'])->register();
        });

        Particle::mount('market-extensions', 'market-extensions')->only(['index', 'show'])->register();
        app(ResourceDiscoveryAutoMounter::class)->mount();

        $routes = collect(Route::getRoutes());
        $this->assertSame(['market-extensions/hooks/events'], $routes
            ->filter(static fn ($route): bool => str_ends_with($route->uri(), 'market-extensions/hooks/events'))
            ->map(static fn ($route): string => $route->uri())->values()->all());
        $this->assertSame(['market-extensions/discovery'], $routes
            ->filter(static fn ($route): bool => str_ends_with($route->uri(), 'market-extensions/discovery'))
            ->map(static fn ($route): string => $route->uri())->values()->all());
    }

    public function test_explicit_hook_events_true_survives_a_relative_mount_with_parent(): void
    {
        Particle::mount('market-extensions', 'market-extensions')->only(['index', 'show'])->register();

        Particle::relative('sellers', RelativeMountSeller::class, via: 'extensions', routes: function (): void {
            Particle::mount('market-extensions', 'market-extensions')->only(['show'])->hookEvents()->register();
        });

        $this->assertContains('sellers.market-extensions.hooks.events', collect(Route::getRoutes())->map(
            static fn ($route): string => (string) $route->getName(),
        )->all());
    }

    public function test_ops_only_registration_does_not_own_relative_catalogs(): void
    {
        Route::post('market-extensions/archive', fn () => 'ok')
            ->defaults(ParticleOperationController::RESOURCE, 'market-extensions')
            ->defaults(ParticleOperationController::NAME, 'archive');

        Particle::relative('sellers', RelativeMountSeller::class, via: 'extensions', routes: function (): void {
            Particle::mount('market-extensions', 'market-extensions')->only(['show'])->register();
        });

        Route::getRoutes()->refreshNameLookups();
        $this->assertNotNull(Route::getRoutes()->getByName('sellers.market-extensions.hooks.events'));

        app(ResourceDiscoveryAutoMounter::class)->mount();

        Route::getRoutes()->refreshNameLookups();
        $this->assertNotNull(Route::getRoutes()->getByName('sellers.market-extensions.discovery'));
    }
}

class RelativeMountSeller extends Model
{
    protected $table = 'sellers';

    public function extensions(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(self::class);
    }
}

class RelativeMountSellerScope
{
    public static function via(RelativeMountSeller $seller, Builder $query): Builder
    {
        return $query;
    }
}
