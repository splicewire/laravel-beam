<?php

namespace Splicewire\Beam\Doctor\Support;

use Composer\InstalledVersions;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use JsonException;
use RuntimeException;
use Splicewire\Beam\Config\ConfigSectionRegistry;
use Splicewire\Beam\Install\ComposerVendorDirectory;

/**
 * The census of declared config roots and who owns each (config-sections ticket 13, Part 3, taken report-only under
 * coord clamp (a), LANE-B-2330; population corrected under LANE-B-2370).
 *
 * **Scope and unit.** The unit is ONE config root. The scope is the whole install — EVERY installed package plus the
 * host root — because a root that is unowned by design can belong to a third-party package (Spatie, Horizon, Sanctum)
 * or to the host's own `config/`, and a census that only saw the beam family would silently omit exactly those roots.
 * This is deliberately WIDER than env-prefix discovery ({@see EnvPrefixCensus::installedPackages()}, which stays scoped
 * to {@see FacadeConformanceScope::FAMILY_VENDORS}); the two scopes are kept separate on purpose.
 *
 * **Two probes**, as the ticket requires:
 *
 * - the REGISTRATIONS — {@see ConfigSectionRegistry}, which holds one entry per declared root with its owner (a composer
 *   name, or `host`) and the package file a provider's `mergeConfigFrom()` merged;
 * - the config/ FILE TREE — every `config/<path>.php` an installed package (or the host root) ships, its root read off
 *   the path (`/` → `.`, so `config/beam/core.php` → `beam.core`), the shape a root takes before any section declares it.
 *
 * A root a registration owns is classified from the registry (source `registry`); a root only the file tree found is
 * classified from the package whose tree holds it (source `config-tree`). The owner's FAMILY — whether a Config Section
 * is expected of it — is decided from the owning package's DECLARED REQUIRES, read from Composer's `installed.json`, not
 * from its vendor prefix or an exact-name list: the host and framework/app-native roots are `host`; a package whose
 * requires reach `splicewire/laravel-beam` (transitively), and beam itself, are `beam`; a family-vendor package that
 * does NOT require beam is `beam-free` (it ships config but does not sit on the beam ladder — the sitemap/mdx/provision
 * shape); any other vendor is `third-party`. A root whose family is `beam-free` or `third-party` and that no section
 * declares is **unowned by design**: ticket 13's coverage gate must pass it, never fail it.
 *
 * **What the gate reads from here** (ticket 13's Contract step, root 78a46792). The census still gates nothing itself;
 * {@see \Splicewire\Beam\Doctor\ConfigSectionCoverageAudit} asks it two questions:
 *
 * - {@see self::exempt()}: is a declared root outside the gate? A root whose family is exempt is, and so is a root a
 *   section declares over a file an exempt package ships (`shippedFamily`): the flagship declares `media-library`, but
 *   spatie ships it, so it is reported as info, not gated (root 6434c895).
 * - {@see self::undeclaredOnLadder()}: which beam-ladder roots have no section yet? The audit reports them; it does not
 *   fail on them while migrate is unfinished.
 *
 * **A file name is not the root.** A provider may merge `config/beam/market-packages.php` under `beam.market_packages`.
 * Probe 2 therefore maps a tree file that is a registered section's package file onto that section's root, rather than
 * deriving a second, never-declarable root from the path.
 */
class ConfigRootCensus
{
    /** Families a Config Section is not expected of: undeclared, they are unowned by design; declared, the gate skips them. */
    public const EXEMPT_FAMILIES = ['beam-free', 'third-party'];

    /** The core package whose (transitive) requirers sit on the beam config ladder. */
    private const BEAM = 'splicewire/laravel-beam';

    /**
     * The Laravel framework package. Its config roots (app, auth, cache, database, logging, mail, queue, session, …) are
     * the host's own framework config — published into the host `config/` tree — so they are `host`, not a third-party
     * dependency (coord ruling: "framework and app-native roots are host"). This is the ONE package named by identity:
     * "the framework" cannot be derived from a requires relation, and it is a single definitional anchor, not a
     * maintained allow-list of packages (which is the mechanism LANE-B-2365 rejected for beam-free).
     */
    private const FRAMEWORK = 'laravel/framework';

    /**
     * The installed packages this census scans, each `{name, path, requires, isRoot}` (`path` null for a package with no
     * tree, whose requires still count toward the ladder): `null` reads the whole install
     * from Composer's `installed.json` plus the host root. A test passes fixture entries to drive classification through
     * the same code the production read feeds.
     *
     * @var list<array{name: string, path: ?string, requires?: list<string>, isRoot?: bool}>|null
     */
    private ?array $installed;

    /** @var array<string, true>|null memoised set of package names on the beam ladder (requires beam, transitively). */
    private ?array $ladder = null;

    /**
     * @param  list<array{name: string, path: ?string, requires?: list<string>, isRoot?: bool}>|null  $installed  null
     *                                                                                                            reads the production install ({@see self::readInstalled()}); a test passes fixture entries.
     * @param  string|null  $installedFile  the `installed.json` the production read parses; null resolves the running
     *                                      install's. A test passes a fixture file to drive the production read's refusals.
     */
    public function __construct(
        private ConfigSectionRegistry $registry,
        ?array $installed = null,
        private ?string $installedFile = null,
    ) {
        $this->installed = $installed;
    }

    /**
     * Every census root, keyed by root, each carrying its owner, the probe that decided the owner, the owner's family,
     * whether a section declares it, and the first OTHER package whose config/ tree ships it (`shippedBy`, with its
     * family; null when only the owner ships it). Sorted by root.
     *
     * @return array<string, array{root: string, owner: string, source: string, family: string, declared: bool, shippedBy: ?string, shippedFamily: ?string}>
     */
    public function roots(): array
    {
        $census = [];
        $byPackageFile = [];

        // Probe 1 — the registrations. Authoritative for a declared root: the registry carries the owner.
        foreach ($this->registry->all() as $registered) {
            $owner = $registered->owner;
            $census[$registered->root()] = [
                'root' => $registered->root(),
                'owner' => $owner,
                'source' => 'registry',
                'family' => $this->familyOf($owner),
                'declared' => true,
                'shippedBy' => null,
                'shippedFamily' => null,
            ];

            $file = $registered->packageFile !== null ? realpath($registered->packageFile) : false;

            if ($file !== false) {
                $byPackageFile[$file] = $registered->root();
            }
        }

        // Probe 2 — the config/ file tree of every installed package, then the host root LAST (so a root a vendor
        // package ships is attributed to that vendor, and only a root the host alone holds is attributed to host). A
        // tree file that a section registered as its package file is that section's root, whatever its path spells. A
        // root a registration already owns stays as probe 1 decided, noting the first other package that ships it; a
        // root only a tree found is owned by the package whose tree holds it, and no section declares it yet.
        foreach ($this->installed() as $entry) {
            $isRoot = $entry['isRoot'] ?? false;
            $owner = $isRoot ? 'host' : $entry['name'];

            if ($entry['path'] === null) {
                continue;
            }

            foreach (self::rootsInTree($entry['path']) as $treeRoot => $file) {
                $configRoot = $byPackageFile[$file] ?? $treeRoot;

                if (isset($census[$configRoot])) {
                    if (! $isRoot && $census[$configRoot]['shippedBy'] === null && $census[$configRoot]['owner'] !== $owner) {
                        $census[$configRoot]['shippedBy'] = $owner;
                        $census[$configRoot]['shippedFamily'] = $this->familyOf($owner);
                    }

                    continue;
                }

                $census[$configRoot] = [
                    'root' => $configRoot,
                    'owner' => $owner,
                    'source' => 'config-tree',
                    'family' => $this->familyOf($owner),
                    'declared' => false,
                    'shippedBy' => null,
                    'shippedFamily' => null,
                ];
            }
        }

        ksort($census);

        return $census;
    }

    /**
     * The census roots that are unowned by design: no section declares them, and their owner's family is one a Config
     * Section is not expected of (`beam-free` or `third-party`). Ticket 13's gate passes these; here they are listed.
     *
     * @return array<string, array{root: string, owner: string, source: string, family: string, declared: bool, shippedBy: ?string, shippedFamily: ?string}>
     */
    public function unownedByDesign(): array
    {
        return array_filter(
            $this->roots(),
            static fn (array $entry): bool => ! $entry['declared'] && in_array($entry['family'], self::EXEMPT_FAMILIES, true),
        );
    }

    /**
     * The beam-ladder roots no section declares yet: the migrate work still owed. The gate reports these and does not
     * fail on them (root 78a46792).
     *
     * @return array<string, array{root: string, owner: string, source: string, family: string, declared: bool, shippedBy: ?string, shippedFamily: ?string}>
     */
    public function undeclaredOnLadder(): array
    {
        return array_filter($this->roots(), static fn (array $entry): bool => ! $entry['declared'] && $entry['family'] === 'beam');
    }

    /**
     * Whether a census root sits outside the gate: its owner's family is exempt, or an exempt package ships the file a
     * section declares over (the flagship's `media-library`, which spatie ships; root 6434c895). Everything else a
     * section declares is gated.
     *
     * @param  array{family: string, shippedFamily?: ?string}  $entry
     */
    public static function exempt(array $entry): bool
    {
        return in_array($entry['family'], self::EXEMPT_FAMILIES, true)
            || in_array($entry['shippedFamily'] ?? null, self::EXEMPT_FAMILIES, true);
    }

    /**
     * The owner's family, decided from the owning package's declared requires (not its vendor prefix or a name list):
     * `host` for the host and framework/app-native roots; `beam` for beam itself and any package whose requires reach
     * beam transitively; `beam-free` for a family-vendor package that does not require beam; `third-party` otherwise.
     */
    public function familyOf(string $owner): string
    {
        if ($owner === 'host' || $owner === self::FRAMEWORK) {
            return 'host';
        }

        if (isset($this->ladder()[$owner])) {
            return 'beam';
        }

        $vendor = strstr($owner, '/', true);

        if ($vendor !== false && in_array($vendor, FacadeConformanceScope::FAMILY_VENDORS, true)) {
            return 'beam-free';
        }

        return 'third-party';
    }

    /**
     * The set of package names on the beam ladder: {@see self::BEAM} itself and every installed package whose declared
     * requires reach it transitively. The host root never sits on the ladder (it is always `host`).
     *
     * @return array<string, true>
     */
    private function ladder(): array
    {
        if ($this->ladder !== null) {
            return $this->ladder;
        }

        $requires = [];

        foreach ($this->installed() as $entry) {
            if ($entry['isRoot'] ?? false) {
                continue;
            }

            $requires[$entry['name']] = $entry['requires'] ?? [];
        }

        $ladder = [self::BEAM => true];

        do {
            $changed = false;

            foreach ($requires as $name => $deps) {
                if (isset($ladder[$name])) {
                    continue;
                }

                foreach ($deps as $dep) {
                    if (isset($ladder[$dep])) {
                        $ladder[$name] = true;
                        $changed = true;

                        break;
                    }
                }
            }
        } while ($changed);

        return $this->ladder = $ladder;
    }

    /**
     * @return list<array{name: string, path: ?string, requires?: list<string>, isRoot?: bool}>
     */
    private function installed(): array
    {
        return $this->installed ??= self::readInstalled($this->installedFile);
    }

    /**
     * The whole install from Composer's `installed.json` (name, absolute path, package-only requires) plus the host
     * root appended LAST. `installed.json` is read from the vendor dir {@see ComposerVendorDirectory} resolves from the
     * registered loaders, never beside whichever `Composer\InstalledVersions` file won the class definition, so the
     * same read serves a host install and a package checkout; its `require` map is the authoritative source for the
     * beam ladder (the runtime {@see InstalledVersions} API does not expose requires).
     *
     * **A missing, malformed or mis-shaped file throws** (ticket 13 precondition 2). The census is the gate's skip-set,
     * so a partial read would pass roots it never saw; the audit reports a census that throws as Warn instead.
     *
     * @return list<array{name: string, path: ?string, requires: list<string>, isRoot: bool}>
     *
     * @throws RuntimeException when the file is missing or unreadable, or is not Composer 2's `{packages: [...]}` shape
     * @throws JsonException when the file is not JSON
     */
    private static function readInstalled(?string $file = null): array
    {
        $entries = [];

        $file ??= ComposerVendorDirectory::resolve(self::hostBasePath()).'/composer/installed.json';

        if (! is_file($file)) {
            throw new RuntimeException("Composer installed.json not found at {$file}, so the install cannot be censused.");
        }

        $contents = file_get_contents($file);

        if ($contents === false) {
            throw new RuntimeException("Composer installed.json at {$file} could not be read.");
        }

        $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($data) || ! is_array($data['packages'] ?? null) || ! array_is_list($data['packages'])) {
            throw new RuntimeException("Composer installed.json at {$file} has no packages list, so the install cannot be censused.");
        }

        $vendorComposer = dirname($file);

        foreach ($data['packages'] as $index => $package) {
            if (! is_array($package) || ! is_string($package['name'] ?? null)) {
                throw new RuntimeException("Composer installed.json at {$file}: package #{$index} has no name.");
            }

            $name = $package['name'];

            // `require` decides the family (beam / beam-free), so a present one must be a JSON object of package
            // names: anything else is refused, never read as "requires nothing" (build-qa, cs13ct). Absent is valid.
            $require = $package['require'] ?? [];

            if (! is_array($require) || array_filter(array_keys($require), static fn ($dep): bool => ! is_string($dep)) !== []) {
                throw new RuntimeException("Composer installed.json at {$file}: package {$name} has a malformed require, so the install cannot be censused.");
            }

            $installPath = $package['install-path'] ?? null;

            if ($installPath !== null && ! is_string($installPath)) {
                throw new RuntimeException("Composer installed.json at {$file}: package {$name} has a malformed install-path, so the install cannot be censused.");
            }

            // A metapackage (no install path) or a package whose tree is missing has no config/ tree to read, but its
            // requires still carry the ladder: a beam package can reach beam only through one of them.
            $path = $installPath !== null ? realpath($vendorComposer.'/'.$installPath) : false;

            $entries[] = [
                'name' => $name,
                'path' => $path !== false && is_dir($path) ? $path : null,
                'requires' => array_values(array_filter(array_keys($require), static fn (string $dep): bool => str_contains($dep, '/'))),
                'isRoot' => false,
            ];
        }

        $root = self::rootEntry(InstalledVersions::getRootPackage());

        if ($root !== null) {
            $entries[] = $root;
        }

        return $entries;
    }

    /**
     * The census entry of the root package, read from what the host's Composer runtime reports, or null when that
     * names no directory. The array's shape is the host Composer runtime's: beam declares no minimum Composer runtime
     * API, so every key is checked here and none is taken from Composer's own docblock.
     *
     * @param  array<array-key, mixed>  $root
     * @return array{name: string, path: string, requires: list<string>, isRoot: bool}|null
     */
    private static function rootEntry(array $root): ?array
    {
        $rootPath = isset($root['install_path']) && is_string($root['install_path']) ? realpath($root['install_path']) : false;

        if ($rootPath === false || ! is_dir($rootPath)) {
            return null;
        }

        return [
            'name' => is_string($root['name'] ?? null) ? $root['name'] : 'host',
            'path' => $rootPath,
            'requires' => [],
            'isRoot' => true,
        ];
    }

    /** The running app's base path, preferred among the registered vendor dirs; null outside an application. */
    private static function hostBasePath(): ?string
    {
        $app = Container::getInstance();

        return $app instanceof Application ? $app->basePath() : null;
    }

    /**
     * The config roots a package's `config/` tree declares, by the path convention (`config/beam/core.php` →
     * `beam.core`), each mapped to the file's real path, sorted by root.
     *
     * The directory must be spelled exactly `config` (ticket 13 precondition 1): on a case-insensitive filesystem
     * `is_dir('…/config')` also finds symfony's `Config/` class directory, whose PHP classes are not config files. The
     * spelling is checked against the directory listing, which reports the name as it is stored.
     *
     * @return array<string, string>
     */
    private static function rootsInTree(string $packageRoot): array
    {
        $dir = $packageRoot.'/config';

        if (! is_dir($dir) || ! in_array('config', scandir($packageRoot) ?: [], true)) {
            return [];
        }

        $roots = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $entry) {
            /** @var \SplFileInfo $entry */
            if (! $entry->isFile() || ! str_ends_with($entry->getFilename(), '.php')) {
                continue;
            }

            $relative = ltrim(substr($entry->getPathname(), strlen($dir)), '/');
            $roots[(string) preg_replace('/\.php$/', '', str_replace('/', '.', $relative))] = (string) ($entry->getRealPath() ?: $entry->getPathname());
        }

        ksort($roots);

        return $roots;
    }
}
