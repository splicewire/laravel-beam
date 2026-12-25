<?php

namespace Splicewire\Beam\Discovery;

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Splicewire\Beam\Http\Particle\ParticleController;
use Splicewire\Beam\Http\Particle\ParticleOperationController;
use Splicewire\Beam\Routing\RouteMetadataReader;

/**
 * **The route table is the join** (api-surface-coherence 41, built by 105).
 *
 * The re-appraisal that led to 41 priced the converged listing as a union over N registries and found
 * it blocked by the registry kernel's no-wildcard-root constraint (`beam.particle.*.ops` does not
 * exist). That priced the WRONG join. Every sub-surface already stamps its resource onto its own
 * routes, so the route table is a join that has already happened: one existing function
 * ({@see RouteMetadataReader::resourceKey()}), in memory, no cross-registry union anywhere.
 *
 * The population that falls out is not the same set as "the declared resources", and both directions of
 * the difference are load-bearing (measured on the flagship, 2026-08-28):
 *
 * - **Four stamped keys are not declared at all** — `disclosures`, `guest-links`, `market-products`,
 *   `releases`. A registry union would publish no listing for routes that demonstrably exist.
 * - **Thirteen declared keys have no stamped route** — `invitations`, `concepts`, `conduits`, `teams`,
 *   `me`, `tenants`, … A registry union would invent thirteen listings with nothing in them.
 *
 * A route-table read gets both right by construction, which is why 105's acceptance says *"all keys
 * with a stamped route"* rather than *"all registered resources"*.
 *
 * ## Deriving the mount root
 *
 * A mount is not stored anywhere — `Particle::mount('circuits')` leaves no artifact behind but its
 * routes — so the root is RECOVERED from each route by removing its own sub-surface tail. That step is
 * sub-surface-aware rather than a longest-common-prefix over the key's URIs, and it has to be. The
 * clearest case is the one it was built against, BEFORE particle-operation-surface 12: every one of
 * `market-products`' four routes was
 * `api/operator/beam-market/review/market-products/{id}/op/{name}`, whose longest common prefix ends at
 * `…/{id}/op` — and `op` is a LITERAL, which the trailing-parameter strip cannot remove. Knowing the
 * route is an OPERATION is what recovers `…/market-products`.
 *
 * The canonical spelling is `…/market-products/{id}/{name}`. The tail is the operation's declared
 * name and is dropped by identity before stripping coordinates. Literal `op` segments in the mount
 * prefix are ordinary resource path segments and remain intact.
 *
 * Roots that nest then absorb into their shortest ancestor, which is what folds `api/v1/beam/schemas`,
 * `…/schemas/freeze` and `…/schemas/{stem}/latest` into one mount instead of four — and leaves
 * genuinely separate mounts (`api/v1/hooks` vs `api/operator/hooks`) standing as two.
 */
class ResourceMountMap
{
    public function __construct(
        protected Router $router,
        protected RouteMetadataReader $meta,
    ) {}

    /**
     * Every mount with at least one stamped route, keyed by nothing — a flat list, because a resource
     * may legitimately appear more than once.
     *
     * @return list<ResourceMount>
     */
    public function mounts(): array
    {
        $byResource = [];

        $hasParentMount = [];

        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            $resource = $this->meta->resourceKey($route);

            if ($resource !== null && $this->isFlatCrudRoute($route, $resource)) {
                $hasParentMount[$resource] = true;
            }
        }

        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            $resource = $this->meta->resourceKey($route);

            if ($resource === null) {
                continue;
            }

            // A relative-only resource still needs discovery. Once a flat mount exists, relative
            // exposures add no second discovery surface.
            if (isset($route->defaults[ParticleController::RELATIVE]) && isset($hasParentMount[$resource])) {
                continue;
            }

            // The listing's own routes are not part of the population that DEFINES a mount. Left in,
            // the map would re-derive the same mounts from its own output on a second pass — harmless
            // today, and a trap the moment someone mounts a listing by hand at a root of their own.
            if (SubSurface::of($route) === SubSurface::DISCOVERY) {
                continue;
            }

            $byResource[$resource][$this->rootOf($route)][] = $route;
        }

        ksort($byResource);

        $mounts = [];

        foreach ($byResource as $resource => $byRoot) {
            foreach ($this->absorbNestedRoots(array_keys($byRoot)) as $root) {
                $routes = [];

                foreach ($byRoot as $candidate => $list) {
                    if ($candidate === $root || str_starts_with($candidate, $root.'/')) {
                        $routes = array_merge($routes, $list);
                    }
                }

                $mounts[] = new ResourceMount(
                    resource: $resource,
                    root: $root,
                    nameStem: $this->nameStem($resource, $routes),
                    routes: $routes,
                    middleware: $this->commonMiddleware($routes),
                    side: $this->commonSide($routes),
                );
            }
        }

        return $mounts;
    }

    public function hasFlatMount(string $resourceKey): bool
    {
        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            if ($this->isFlatCrudRoute($route, $resourceKey)) {
                return true;
            }
        }

        return false;
    }

    /** One shared definition of a flat resource owner: only its CRUD surface counts, never operations. */
    protected function isFlatCrudRoute(Route $route, string $resourceKey): bool
    {
        return ! isset($route->defaults[ParticleController::RELATIVE])
            && $this->meta->resourceKey($route) === $resourceKey
            && SubSurface::of($route) === SubSurface::CRUD;
    }

    /**
     * The URI a route hangs off, with its own sub-surface tail removed.
     *
     * The trailing-parameter strip at the end is shared by every arm and is what turns `…/circuits/{id}`
     * into `…/circuits`. It is a WHILE rather than an IF only so a two-parameter tail cannot survive it;
     * no shipped shape needs the second turn.
     */
    protected function rootOf(Route $route): string
    {
        $segments = explode('/', trim($route->uri(), '/'));
        $defaults = $route->defaults;

        if (isset($defaults[ParticleOperationController::NAME])) {
            // Strip the declared operation tail, preserving literal `op` segments in its mount prefix.
            $name = (string) $defaults[ParticleOperationController::NAME];
            $segments = $this->sliceBeforeLast($segments, $name);
        } elseif (SubSurface::of($route) === SubSurface::EVENTS) {
            $segments = $this->sliceBeforeLast($segments, 'hooks');
        } elseif (SubSurface::of($route) === SubSurface::FILTERS) {
            $segments = $this->sliceBeforeLast($segments, 'filters');
        }

        while ($segments !== [] && str_starts_with((string) end($segments), '{')) {
            array_pop($segments);
        }

        return implode('/', $segments);
    }

    /**
     * @param  list<string>  $segments
     * @return list<string>
     */
    protected function sliceBeforeLast(array $segments, string $needle): array
    {
        for ($i = count($segments) - 1; $i >= 0; $i--) {
            if ($segments[$i] === $needle) {
                return array_slice($segments, 0, $i);
            }
        }

        return $segments;
    }

    /**
     * Fold a root into its shortest ancestor. Shallowest first, so an ancestor is always decided before
     * anything that could nest under it.
     *
     * @param  list<string>  $roots
     * @return list<string>
     */
    protected function absorbNestedRoots(array $roots): array
    {
        usort($roots, fn ($a, $b) => substr_count($a, '/') <=> substr_count($b, '/') ?: strcmp($a, $b));

        $kept = [];

        foreach ($roots as $root) {
            foreach ($kept as $ancestor) {
                if ($root === $ancestor || str_starts_with($root, $ancestor.'/')) {
                    continue 2;
                }
            }

            $kept[] = $root;
        }

        return $kept;
    }

    /**
     * The route-name stem the listing inherits — the mount's own longest common name prefix, truncated
     * at the stamp.
     *
     * **Inherited, not derived from the stamp, and that is the same rule 106 landed on.** The two hook
     * catalogs it flagged (`thread.hooks.events` on stamp `threads`, `statuses.hooks.events` on stamp
     * `model-statuses`) take their stem from their hand-written index route's own name, "exactly as
     * their filter siblings already do (`thread.filters.*`)". A listing that named itself
     * `threads.discovery` beside `thread.index` and `thread.filters.*` would introduce the drift rather
     * than inherit it.
     *
     * The truncation at the stamp is what stops `plans.checkout` — the only named route on that
     * mount — from yielding `plans.checkout.discovery`. Falls back to the stamp when the mount's
     * routes share no name at all (one unnamed route is enough to empty the intersection).
     *
     * @param  list<Route>  $routes
     */
    protected function nameStem(string $resource, array $routes): string
    {
        $common = null;

        foreach ($routes as $route) {
            $name = (string) $route->getName();
            $segments = $name === '' ? [] : explode('.', $name);

            if ($common === null) {
                $common = $segments;

                continue;
            }

            $shared = [];

            foreach ($common as $i => $segment) {
                if (($segments[$i] ?? null) !== $segment) {
                    break;
                }

                $shared[] = $segment;
            }

            $common = $shared;
        }

        $common ??= [];

        $stamp = array_search($resource, $common, true);

        if ($stamp !== false) {
            $common = array_slice($common, 0, $stamp + 1);
        }

        return $common === [] ? $resource : implode('.', $common);
    }

    /**
     * The cross-instance side every route in the mount was served for (`Sides::serve` tags the route action), or null
     * when they declare none or differ. The listing is mounted outside that group, exactly as for the middleware, so it
     * inherits the side from here (ux-walkthrough UX-07).
     *
     * @param  list<Route>  $routes
     */
    protected function commonSide(array $routes): ?string
    {
        $sides = array_values(array_unique(array_map(fn (Route $route) => $route->getAction('side'), $routes)));

        return count($sides) === 1 && is_string($sides[0]) ? $sides[0] : null;
    }

    /**
     * Middleware every route in the mount carries.
     *
     * The listing route is mounted OUTSIDE the group that produced the mount — a boot-time pass over the
     * finished route table has no group to join — so it would otherwise ship unauthenticated beside
     * routes behind `auth:sanctum` and a tenancy stack. Taking the INTERSECTION rather than one
     * representative route's stack is the conservative reading of "reaching this mount at all": a
     * middleware only some of the mount's routes carry gates those routes, and the listing reports them
     * per-route through {@see RouteReachability} instead.
     *
     * ⚠️ `gatherMiddleware()` asks the controller for its middleware, which INSTANTIATES the controller
     * and caches it on the route. This runs at boot ({@see ResourceDiscoveryAutoMounter}), so every
     * mounted `ParticleController` used to be built before the first request, freezing its constructor
     * graph — the `ParticleWriter`, and through it the event dispatcher and write gate — as it stood at
     * boot. A request then wrote through that stale writer: `Event::fake()` never saw
     * `BeamParticlePersisted`, and a worker would reuse one controller across requests. The instance
     * is dropped again unless the route already held one, so this read leaves the route as it found it.
     *
     * @param  list<Route>  $routes
     * @return list<string>
     */
    protected function commonMiddleware(array $routes): array
    {
        $common = null;

        foreach ($routes as $route) {
            $alreadyResolved = $route->controller !== null;
            $middleware = array_values(array_filter($route->gatherMiddleware(), 'is_string'));

            if (! $alreadyResolved) {
                $route->controller = null;
            }

            $common = $common === null
                ? $middleware
                : array_values(array_intersect($common, $middleware));
        }

        return $common ?? [];
    }
}
