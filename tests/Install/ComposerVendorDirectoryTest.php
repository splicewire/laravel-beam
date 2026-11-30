<?php

namespace Splicewire\Beam\Tests\Install;

use Composer\Autoload\ClassLoader;
use Illuminate\Support\Facades\File;
use ReflectionProperty;
use Splicewire\Beam\Install\ComposerVendorDirectory;
use Splicewire\Beam\Localization\TextNamespaces;
use Splicewire\Beam\Tests\TestCase;

/**
 * The host's vendor dir comes from the REGISTERED Composer loaders, not from the file that won the
 * `Composer\Autoload\ClassLoader` definition.
 *
 * With Herd Studio on, `auto_prepend_file` includes `dump.phar`, whose own autoloader defines `ClassLoader` first;
 * reflecting on the class then named the phar's vendor dir, which has no `installed.json`, so
 * `TextNamespaces::fromComposer` saw no packages and every family `lang/` namespace went unhinted. In this suite
 * the class always comes from the package's own vendor, so the base red cannot be reproduced here; it is shown
 * by a plain Herd PHP probe of the host. These tests pin the resolution order on the seam the fix reads: a
 * foreign loader registered first, base-path preference, the base-path fallback and the testbench fallback.
 */
class ComposerVendorDirectoryTest extends TestCase
{
    private string $root;

    /** @var list<ClassLoader> */
    private array $registered = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/beam-vendor-dir-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists($this->root);
        $this->root = realpath($this->root) ?: $this->root;
    }

    protected function tearDown(): void
    {
        foreach ($this->registered as $loader) {
            $loader->unregister();
        }
        File::deleteDirectory($this->root);

        parent::tearDown();
    }

    public function test_a_foreign_loader_registered_first_does_not_win(): void
    {
        $app = $this->host('app', ['splicewire/laravel-beam-tenancy']);
        $this->register($app.'/vendor');
        $this->register($this->foreignVendor()); // registered last with prepend, so it is FIRST in the registry

        $keys = array_keys(ClassLoader::getRegisteredLoaders());
        $this->assertSame($this->root.'/phar/vendor', $keys[0], 'the foreign loader must come first for this test to mean anything');

        $vendor = ComposerVendorDirectory::resolve($app);

        $this->assertSame($app.'/vendor', $vendor);
        $this->assertArrayHasKey(
            'splicewire/laravel-beam-tenancy',
            TextNamespaces::fromComposer($vendor, $app.'/composer.json')->familyPackages(),
        );
    }

    public function test_the_loader_under_the_base_path_is_preferred(): void
    {
        $app = $this->host('app', ['splicewire/laravel-beam-tenancy']);
        $other = $this->host('other', ['splicewire/laravel-beam-commerce']);
        $this->register($app.'/vendor');
        $this->register($other.'/vendor'); // first in the registry, and it holds an installed.json too

        $this->assertSame($app.'/vendor', ComposerVendorDirectory::resolve($app));
        $this->assertSame($other.'/vendor', ComposerVendorDirectory::resolve($other));
        $this->assertSame($other.'/vendor', ComposerVendorDirectory::resolve(), 'with no base path the first qualifying loader wins');
    }

    public function test_the_base_path_vendor_is_used_when_no_registered_loader_qualifies(): void
    {
        $app = $this->host('app', ['splicewire/laravel-beam-tenancy']);

        $this->withRegistry([$this->foreignVendor() => new ClassLoader($this->root.'/phar/vendor')], function () use ($app): void {
            $this->assertSame($app.'/vendor', ComposerVendorDirectory::resolve($app));
        });
    }

    public function test_the_reflected_class_file_is_the_last_resort(): void
    {
        $reflected = dirname((string) (new \ReflectionClass(ClassLoader::class))->getFileName(), 2);

        $this->withRegistry([], function () use ($reflected): void {
            $this->assertSame($reflected, ComposerVendorDirectory::resolve($this->root.'/nowhere'));
            $this->assertSame($reflected, ComposerVendorDirectory::resolve());
        });
    }

    public function test_the_package_suite_still_resolves_its_own_vendor(): void
    {
        $vendor = ComposerVendorDirectory::resolve($this->app->basePath());

        $this->assertFileExists($vendor.'/composer/installed.json');
        $this->assertSame(
            realpath(dirname((string) (new \ReflectionClass(ClassLoader::class))->getFileName(), 2)),
            realpath($vendor),
        );
    }

    /**
     * A host root with a project composer.json and a vendor dir whose installed.json lists the given packages.
     *
     * @param  list<string>  $packages
     */
    private function host(string $name, array $packages): string
    {
        $root = $this->root.'/'.$name;
        File::ensureDirectoryExists($root.'/vendor/composer');
        File::put($root.'/composer.json', json_encode(['name' => 'acme/'.$name, 'type' => 'project'], JSON_THROW_ON_ERROR));

        $entries = [];
        foreach ($packages as $package) {
            File::ensureDirectoryExists($root.'/vendor/'.$package.'/lang');
            $entries[] = ['name' => $package, 'install-path' => '../'.$package];
        }
        File::put($root.'/vendor/composer/installed.json', json_encode(['packages' => $entries], JSON_THROW_ON_ERROR));

        return realpath($root) ?: $root;
    }

    /** A vendor dir like the phar's: it registers a loader but carries no installed.json. */
    private function foreignVendor(): string
    {
        File::ensureDirectoryExists($this->root.'/phar/vendor/composer');

        return $this->root.'/phar/vendor';
    }

    private function register(string $vendorDir): void
    {
        $loader = new ClassLoader($vendorDir);
        $loader->register(true);
        $this->registered[] = $loader;
    }

    /**
     * Run with the loader registry replaced, then restore it, so a case can stand where no real loader qualifies.
     *
     * @param  array<string, ClassLoader>  $loaders
     */
    private function withRegistry(array $loaders, callable $run): void
    {
        $registry = new ReflectionProperty(ClassLoader::class, 'registeredLoaders');
        $saved = $registry->getValue();

        try {
            $registry->setValue(null, $loaders);
            $run();
        } finally {
            $registry->setValue(null, $saved);
        }
    }
}
