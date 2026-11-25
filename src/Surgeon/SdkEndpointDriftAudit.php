<?php

namespace Splicewire\Beam\Surgeon;

use Illuminate\Support\Facades\Route;
use Rushing\Doctor\DoctorAudit;
use Rushing\Doctor\Finding;
use Rushing\Surgeon\Operation\FixableFinding;
use Rushing\Surgeon\Operation\OperationSuggestion;
use Rushing\Surgeon\Operation\SuggestsOperations;
use Rushing\Surgeon\Rewrite\LiteralRewriteOperation;

/**
 * The host-aware SDK endpoint-drift audit (dogfood campaign). The published Saloon SDK
 * `splicewire/laravel-connector` has request classes whose `resolveEndpoint()` string literal can drift from the
 * app's REAL route table — the marquee case: a class returning `/api/v1/compositions/{id}/render` after
 * the app moved that route to `/api/v1/splice/compositions/{id}/render` (ADR-0124). Nothing caught it
 * until tests failed. This audit is the deterministic pre-pass that would have.
 *
 * It lives in BEAM, not in surgeon: surgeon is FOUNDATION tier and must never know "an SDK endpoint
 * should match a host route" (a `splicewire/laravel-connector` estate fact). Beam owns that estate POLICY and
 * nominates surgeon's generic {@see LiteralRewriteOperation} mechanism via the Finding→Operation
 * bridge — this audit emits a `literal-rewrite` {@see OperationSuggestion} carrying the exact
 * `{file, old, new}` splice.
 *
 * Matching is by **unique suffix**: for a drifted literal with no exact route match, the corrected path
 * is the one real route whose path ends with the SDK literal's own trailing segment-run (past the
 * `/api/v1` prefix). A unique hit is a fixable finding; zero or many is advisory (a Finding with a null
 * suggestion) — the deterministic/agentic seam, upheld: the audit never guesses an ambiguous target.
 */
class SdkEndpointDriftAudit implements DoctorAudit, SuggestsOperations
{
    public const CHECK = 'sdk.endpoint-drift';

    /**
     * @param  list<string>  $packageMounts  API package namespaces that group semantic families.
     * @param  bool  $sourceHost  this host is the server the SDK was generated from ({@see suggestFor()}).
     */
    public function __construct(
        protected string $requestsDir,
        protected array $packageMounts = [],
        protected bool $sourceHost = false,
    ) {}

    /**
     * The plain finding-half for beam's own doctor command (the {@see DoctorAudit} channel): the same
     * diagnosis as {@see suggestOperations()} with the fix-suggestion dropped, so one manifest
     * registration serves both `splicewire:beam:doctor` and surgeon's `surgeon:audit` sweep.
     *
     * @return list<Finding>
     */
    public function run(): array
    {
        return array_map(fn (FixableFinding $f) => $f->finding, $this->suggestOperations());
    }

    /**
     * The default wiring against the generated Saloon SDK, resolved via its normal `vendor/` install
     * (a co-dev path-repo symlink locally, a plain git checkout in CI — either way composer already put
     * it there, so this needs no Workspaces-relative guessing). The package identity is config-driven
     * (`config('beam.client.surgeon.sdk_package')`, default `splicewire/laravel-connector`) so a different beam
     * host scanning its OWN generated SDK just overrides the config, not this class. Kept off the
     * constructor so the class is pure-unit testable
     * ({@see suggestFor()}) with an in-memory fixture — no package, no route table, no DB.
     */
    public static function forClientPackage(?string $requestsDir = null): self
    {
        $requestsDir ??= base_path('vendor/'.config('beam.client.surgeon.sdk_package', 'splicewire/laravel-connector').'/src/Requests');

        return new self(
            $requestsDir,
            config('beam.client.surgeon.sdk_package_mounts', []),
            (bool) config('beam.client.surgeon.sdk_source_host', false),
        );
    }

    /**
     * @return list<FixableFinding>
     */
    public function suggestOperations(): array
    {
        return $this->suggestFor(
            $this->collectSdkLiterals($this->requestsDir),
            $this->collectRoutePaths(),
        );
    }

    /**
     * The pure core — no disk, no route facade. Given the SDK literals ({file, literal} rows) and the
     * app's real route paths, produce one {@see FixableFinding} per drifted literal. Directly unit
     * testable on the ADR-0124 case.
     *
     * ⚠️ **Measured 2026-11-25 (launch 225, class A): the served-prefix gate cannot tell a PARTIAL server
     * from a drifted one.** The tower starter serves a slice of the flagship's API through splicewire/tower:
     * `api/v1/fragments/{attach,search,ingest,discovery}` but not fragments CRUD; some `compositions/{id}`
     * actions but not `augmentation` or `export`; and `context-scopes` under `api/v1/splice/compositions`
     * where the flagship serves `api/v1/context-scopes`. That gave 13 ERRORs, and the last one is the ADR-0124
     * marquee shape exactly. The connector is generated from the FLAGSHIP's spec, so only the flagship's
     * route table is the right answer key. That is a fact about the host, so the host declares it:
     * `beam.client.surgeon.sdk_source_host` (default false). Without the declaration, the connector's
     * literals read inconclusive in prose that names the flag. Literals under a configured package mount
     * (`sdk_package_mounts`) are still measured, because the host that installs such a package serves its
     * API itself.
     *
     * @param  list<array{file: string, literal: string}>  $sdkLiterals
     * @param  list<string>  $routePaths  the app's real route uris (e.g. `api/v1/splice/compositions/{id}/render`)
     * @return list<FixableFinding>
     */
    public function suggestFor(array $sdkLiterals, array $routePaths): array
    {
        if ($sdkLiterals === []) {
            return [new FixableFinding(
                Finding::inconclusive(self::CHECK, 'No SDK endpoint literals were found; endpoint drift was not measured.'),
                null,
            )];
        }

        if ($this->sourceHost) {
            return $this->measure($sdkLiterals, $routePaths);
        }

        $mounted = array_values(array_filter($sdkLiterals, fn (array $row): bool => $this->underPackageMount($row['literal'])));
        $notSource = new FixableFinding(
            Finding::inconclusive(self::CHECK, sprintf(
                'This host does not declare itself the server the SDK was generated from '.
                '(beam.client.surgeon.sdk_source_host is false), so %d endpoint literal(s) outside a package '.
                'mount were not compared with its route table. A host that serves part of that API is not its '.
                'answer key. Not measured here; the source host sets the flag and is measured.',
                count($sdkLiterals) - count($mounted),
            )),
            null,
        );

        if ($mounted === []) {
            return [$notSource];
        }

        $findings = $this->measure($mounted, $routePaths);

        return count($mounted) === count($sdkLiterals) ? $findings : [$notSource, ...$findings];
    }

    /** A literal under a configured package mount (`api/beam-market/...`), which its installing host serves itself. */
    protected function underPackageMount(string $literal): bool
    {
        $segments = explode('/', $this->normalize($this->routeShape($literal)));

        return in_array($segments[1] ?? '', $this->packageMounts, true);
    }

    /**
     * The served-prefix gate and the drift match, over literals this host is the answer key for.
     *
     * @param  list<array{file: string, literal: string}>  $sdkLiterals
     * @param  list<string>  $routePaths
     * @return list<FixableFinding>
     */
    protected function measure(array $sdkLiterals, array $routePaths): array
    {
        $normalizedRoutes = array_map(fn ($p) => $this->normalize($p), $routePaths);
        $routeSet = array_flip($normalizedRoutes);

        $served = $this->servedSdkPrefixes($sdkLiterals, $normalizedRoutes);

        if ($served === []) {
            return [new FixableFinding(
                Finding::inconclusive(self::CHECK, sprintf(
                    'This host serves no route under any prefix the SDK addresses (%s), so it CONSUMES that '.
                    'API over HTTP rather than serving it: all %d endpoint literal(s) would compare against a '.
                    'route table that never held them. Not measured here.',
                    implode(', ', $this->sdkPrefixes($sdkLiterals)),
                    count($sdkLiterals),
                )),
                null,
            )];
        }

        $unserved = [];
        $measured = [];
        foreach ($sdkLiterals as $row) {
            if (in_array($this->prefixOf($row['literal']), $served, true)) {
                $measured[] = $row;
            } else {
                $unserved[] = $row;
            }
        }

        $findings = [];
        if ($unserved !== []) {
            $findings[] = new FixableFinding(
                Finding::inconclusive(self::CHECK, sprintf(
                    'This host serves SDK endpoints under %s only; it serves none of the SDK\'s endpoints under %s, '.
                    'so those %d endpoint literal(s) belong to an API this host consumes rather than serves. '.
                    'Not measured here.',
                    implode(', ', $served),
                    implode(', ', array_values(array_diff($this->sdkPrefixes($sdkLiterals), $served))),
                    count($unserved),
                )),
                null,
            );
        }

        foreach ($measured as $row) {
            $literal = $row['literal'];
            $normalized = $this->normalize($this->routeShape($literal));

            // Exact match — no drift.
            if (isset($routeSet[$normalized])) {
                continue;
            }

            $matches = $this->uniqueSuffixMatches($normalized, $normalizedRoutes);

            if (count($matches) === 1) {
                $corrected = $this->withLeadingSlash($matches[0]);
                $findings[] = new FixableFinding(
                    Finding::fail(self::CHECK, sprintf(
                        'SDK endpoint %s in %s does not match any app route; corrected to %s (unique suffix match).',
                        $literal,
                        basename($row['file']),
                        $corrected,
                    )),
                    new OperationSuggestion(
                        kind: 'literal-rewrite',
                        summary: "Repoint drifted SDK endpoint {$literal} → {$corrected}",
                        payload: [
                            'file' => $row['file'],
                            'old' => $literal,
                            'new' => $this->reshapeToLiteral($literal, $corrected),
                        ],
                    ),
                );

                continue;
            }

            // Zero or ambiguous — advisory: a real drift the audit can see but not safely auto-fix.
            $findings[] = new FixableFinding(
                Finding::fail(self::CHECK, sprintf(
                    'SDK endpoint %s in %s does not match any app route and has %s — manual review.',
                    $literal,
                    basename($row['file']),
                    $matches === [] ? 'no unique suffix match' : count($matches).' candidate routes',
                )),
                null,
            );
        }

        return $findings;
    }

    /**
     * The SDK prefixes this host SERVES, i.e. the prefixes under which the comparison this audit makes
     * has a true answer here at all.
     *
     * ⚠️ **Measured 2026-09-03 (map-drain unit 218): without this gate the audit fabricates one ERROR
     * per SDK request class at every host that is a CLIENT of the API rather than its server.**
     * `splicewire/laravel-connector` is generated from the flagship's OpenAPI spec (its README: *"the
     * request/resource surface is regenerated from the app's OpenAPI spec"*), and ten other roots install
     * it to TALK to that API over HTTP. Readings, booted router, same audit, same hour:
     *
     * ```
     * ~/Herd/splicewire-app   741 routes   534 under api/v1    56 literals    0 findings
     * audiostud · fable · numero · standwell · stephenrushing · thingsontv ·
     * entreport · calcucrypt · splicewire · laravel-satellite-starter ·
     * laravel-tower-starter    57–225 routes     0 under api/v1    56 literals   56 findings
     * ```
     *
     * 56 of 56, at ten roots — 560 ERRORs estate-wide, every one of them the audit noticing that a
     * consumer is not the server. That is a fact about the HOST, and this estate's rule is that an audit
     * throws only on what the declaration's author could have gotten right without knowing which host
     * would load it (`~/Workspaces/splicewire-ecosystem/AGENTS.md`, *"A check whose answer depends on the
     * host must not throw"*). The SDK's author got it right; audiostud's route table is the variable. So
     * the honest report is {@see Finding::inconclusive()} — the estate's own primitive for a population
     * that is empty or unreachable (`api-surface-coherence` 124), which reports `Pass` and gates nothing.
     *
     * The test is deliberately the SDK's own PREFIXES rather than "did everything drift": a host that
     * genuinely serves this API and renamed a path still serves its other endpoints in that semantic family, so a
     * real drift — the ADR-0124 marquee case this audit exists for — stays a Fail. Only the prefixes under
     * which a host serves NONE of the SDK's endpoints are excused, and it says so in prose rather than
     * passing silently.
     *
     * ⚠️ **Measured 2026-09-24 (ux-demo-convergence, G1-TOWER-INSTALLER-RERUN): "any route under the
     * prefix" was too coarse, and re-armed the whole population at hosts that serve a SLICE.** The tower
     * starter mounts `api/device/{code,token}` (splicewire/tower's device authorization, which the
     * connector's two `api/device` requests address) and `api/v1/capabilities` (not an SDK endpoint); a
     * fresh satellite mounts beam-market's `api/beam-market/reporting/*`. Each of those opened the gate for
     * every prefix, and the 55 flagship-only literals (`api/v1/studio/*`, `api/v1/threads`, ...) read as 55
     * ERRORs at a host that was never meant to serve them. So a prefix now counts as served only when the
     * host serves at least one SDK endpoint under it — exactly, or through an `api/`-rooted suffix
     * candidate (so a real rename at the flagship still opens its prefix and still Fails). A host route
     * under the prefix that is no SDK endpoint at all (`api/v1/capabilities`) is not evidence the host
     * serves the SDK's surface. The cost, accepted: a prefix whose EVERY endpoint drifted beyond suffix
     * recognition reads inconclusive rather than failed.
     *
     * @param  list<array{file: string, literal: string}>  $sdkLiterals
     * @param  list<string>  $normalizedRoutes
     * @return list<string>
     */
    protected function servedSdkPrefixes(array $sdkLiterals, array $normalizedRoutes): array
    {
        $routeSet = array_flip($normalizedRoutes);
        $served = [];
        foreach ($sdkLiterals as $row) {
            $prefix = $this->prefixOf($row['literal']);
            if (isset($served[$prefix])) {
                continue;
            }
            $normalized = $this->normalize($this->routeShape($row['literal']));
            if (isset($routeSet[$normalized]) || $this->sameRootCandidates($normalized, $normalizedRoutes) !== []) {
                $served[$prefix] = true;
            }
        }

        return array_values(array_intersect($this->sdkPrefixes($sdkLiterals), array_keys($served)));
    }

    /**
     * Suffix candidates that stay under the literal's own first segment (`api/...`). The drift matcher's
     * suffix test is deliberately loose, but as APPLICABILITY evidence it must not count a web route:
     * the SDK's `/api/v1/login` has the suffix candidates `login` and `passkeys/login` at every host with
     * a login page, and that alone would re-open `api/v1/login` at a host that serves none of it.
     *
     * @param  list<string>  $normalizedRoutes
     * @return list<string>
     */
    protected function sameRootCandidates(string $normalizedLiteral, array $normalizedRoutes): array
    {
        $root = explode('/', $normalizedLiteral)[0].'/';

        return array_values(array_filter(
            $this->uniqueSuffixMatches($normalizedLiteral, $normalizedRoutes),
            fn ($route) => str_starts_with($route, $root),
        ));
    }

    /**
     * Semantic family addressed by a literal. Ordinary API mounts keep two segments (`api/device`),
     * so serving device/code still measures a drifted device/token. Version namespaces (`vN`) and
     * configured package namespaces group unrelated families, so include their next
     * segment: `api/v1/login`, `api/v1/studio`, `api/beam-market/reporting`.
     * Exact and same-root suffix evidence still arms each literal's family independently.
     */
    protected function prefixOf(string $literal): string
    {
        $segments = explode('/', $this->normalize($this->routeShape($literal)));
        $namespace = $segments[1] ?? '';
        $depth = preg_match('/^v\d+$/', $namespace) === 1 || in_array($namespace, $this->packageMounts, true) ? 3 : 2;

        return implode('/', array_slice($segments, 0, $depth));
    }

    /**
     * Distinct semantic families addressed by the SDK; see prefixOf() for namespace depth.
     * A shared `api` root alone is never evidence that a host serves the SDK's surface.
     *
     * @param  list<array{file: string, literal: string}>  $sdkLiterals
     * @return list<string>
     */
    protected function sdkPrefixes(array $sdkLiterals): array
    {
        $prefixes = [];
        foreach ($sdkLiterals as $row) {
            $prefixes[$this->prefixOf($row['literal'])] = true;
        }

        return array_keys($prefixes);
    }

    /**
     * Every real app route's uri. The SDK addresses more than `/api/v1` — admin (`/api/admin/*`) and
     * other-prefix surfaces (`/api/schema-forms/*`) too — so collect ALL uris, not just the version
     * prefix; an omitted surface would otherwise read as drift-by-absence.
     *
     * @return list<string>
     */
    protected function collectRoutePaths(): array
    {
        $paths = [];
        foreach (Route::getRoutes() as $route) {
            $paths[$route->uri()] = true;
        }

        return array_keys($paths);
    }

    /**
     * Extract the `resolveEndpoint()` returned string literal from every request class under a dir.
     * Regex is fine (per the contract) — the literal is a single-line `return '...';` / `return "...";`.
     *
     * @return list<array{file: string, literal: string}>
     */
    protected function collectSdkLiterals(string $dir): array
    {
        if (! is_dir($dir)) {
            return [];
        }

        $literals = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($it as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $literal = $this->extractEndpointLiteral((string) file_get_contents($file->getPathname()));
            if ($literal !== null) {
                $literals[] = ['file' => $file->getPathname(), 'literal' => $literal];
            }
        }

        return $literals;
    }

    /**
     * The `resolveEndpoint()` literal as written in source (keeping its `{$this->id}` interpolation),
     * or null if the class has no static single-literal endpoint.
     */
    public function extractEndpointLiteral(string $source): ?string
    {
        if (! preg_match('/function\s+resolveEndpoint\b/', $source, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $tail = substr($source, $m[0][1]);

        // The endpoint expression: a return that STARTS with a string literal (`'` or `"`), captured
        // whole up to the terminating `;`. Covers the plain `return '/api/x';`, the mid-path concat
        // `return '/api/x/'.$this->id.'/y';`, AND the trailing concat `return '/api/x/'.$this->id;`.
        // The idiom is kept verbatim; routeShape() normalizes concat/interpolation to `{param}`.
        if (! preg_match('/return\s+([\'"].*?)\s*;/s', $tail, $lit)) {
            return null;
        }

        // Strip the outer boundary quotes independently — a plain literal returns as `/api/x`
        // (unchanged behaviour), a concat sheds only its leading/trailing quote and keeps its interior
        // `'.<expr>.'` seams (which routeShape() collapses). Interior quotes never touch the boundary.
        $expr = $lit[1];
        $expr = preg_replace('/^[\'"]/', '', $expr) ?? $expr;
        $expr = preg_replace('/[\'"]$/', '', $expr) ?? $expr;

        return $expr;
    }

    /**
     * The route-shaped form of an SDK literal. SDK requests express a path param two ways: `{$this->id}`
     * string interpolation AND PHP string concatenation (`'.$this->id.'`, `'.ltrim($this->stem, '/').'`).
     * Collapse BOTH to a `{param}` placeholder — the concat segment (a `'.<expr>.'` seam between two
     * quoted pieces) first, then any interpolation — so either shape compares against a real route's
     * `{id}` uri segment.
     */
    public function routeShape(string $literal): string
    {
        // Concat seam: a quote, `.`, an expression, then either `.` + a re-opening quote (mid-path) or
        // end-of-literal (a trailing `'.$this->id`). Non-greedy so `ltrim($x, '/')` internal quotes
        // don't end the seam early, and multiple seams each collapse independently.
        $shaped = preg_replace('/[\'"]\s*\.\s*.+?(?:\s*\.\s*[\'"]|$)/', '{param}', $literal) ?? $literal;

        return preg_replace('/\{[^}]*\}/', '{param}', $shaped) ?? $shaped;
    }

    /**
     * Re-apply the SDK literal's ORIGINAL interpolation tokens onto the corrected route path, so the
     * rewrite preserves `{$this->id}` exactly rather than writing a route-style `{id}`. Positional:
     * the nth placeholder in the corrected path takes the nth token from the original literal.
     */
    protected function reshapeToLiteral(string $originalLiteral, string $correctedPath): string
    {
        // Capture the original's param tokens IN ORDER — either interpolation (`{$this->id}`) or a
        // concat seam (`'.$this->id.'`) — so the corrected literal preserves the source's own idiom.
        preg_match_all('/\{[^}]*\}|[\'"]\s*\.\s*.+?(?:\s*\.\s*[\'"]|$)/', $originalLiteral, $tokens);
        $tokens = $tokens[0];
        $i = 0;

        return preg_replace_callback('/\{[^}]*\}/', function ($m) use ($tokens, &$i) {
            return $tokens[$i++] ?? $m[0];
        }, $correctedPath) ?? $correctedPath;
    }

    /**
     * The real routes whose normalized path ends with the SDK literal's own trailing segment-run past
     * the version prefix — the "unique suffix" candidates.
     *
     * @param  list<string>  $normalizedRoutes
     * @return list<string>
     */
    protected function uniqueSuffixMatches(string $normalizedLiteral, array $normalizedRoutes): array
    {
        $suffix = $this->suffixPastVersion($normalizedLiteral);

        return array_values(array_filter(
            $normalizedRoutes,
            fn ($route) => str_ends_with($route, $suffix) && $route !== $normalizedLiteral,
        ));
    }

    /** The literal's path past the `api/v1` version prefix — the segment-run that must survive a move. */
    protected function suffixPastVersion(string $normalized): string
    {
        if (preg_match('#^api/v\d+/(.*)$#', $normalized, $m)) {
            return $m[1];
        }

        return $normalized;
    }

    /**
     * Slash-insensitive, param-name-insensitive route path — trim boundary slashes and collapse every
     * `{...}` segment (a route's `{id}` and the SDK's `{$this->id}`) to a single `{param}` placeholder,
     * so the two vocabularies compare on path shape alone.
     */
    protected function normalize(string $path): string
    {
        return preg_replace('/\{[^}]*\}/', '{param}', trim($path, '/')) ?? trim($path, '/');
    }

    protected function withLeadingSlash(string $path): string
    {
        return '/'.ltrim($path, '/');
    }
}
