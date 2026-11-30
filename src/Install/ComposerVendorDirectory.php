<?php

namespace Splicewire\Beam\Install;

use Composer\Autoload\ClassLoader;
use ReflectionClass;

/**
 * The directory Composer installed the running host's packages into, found from the REGISTERED loaders rather than
 * from whichever file defined `Composer\Autoload\ClassLoader`.
 *
 * Reflecting on the `ClassLoader` class trusts the definition race: a PHP that loads another Composer autoloader
 * before the app's (Herd's `auto_prepend_file` with Studio on includes `dump.phar`, which ships its own) wins the
 * class, and the reflected file then points inside that phar. The app's autoloader reuses the class and still
 * registers its own loader, keyed by its vendor dir, so the registry names the right directory where the class
 * file does not.
 *
 * Order: a registered loader's vendor dir that holds `composer/installed.json`, preferring the one under
 * `$basePath`; else `$basePath/vendor` when it holds one; else the reflected `ClassLoader` file, which is the
 * package's own vendor dir under its testbench suite.
 */
final class ComposerVendorDirectory
{
    /** @param  string|null  $basePath  the host root (`$app->basePath()`), or null where no app exists */
    public static function resolve(?string $basePath = null): string
    {
        $base = $basePath === null || $basePath === '' ? null : self::normalize($basePath);
        $first = null;

        foreach (array_keys(ClassLoader::getRegisteredLoaders()) as $dir) {
            if (! self::hasInstalledJson($dir)) {
                continue;
            }

            if ($base === null) {
                return $dir;
            }

            $candidate = self::normalize($dir);

            if ($candidate === $base.'/vendor' || str_starts_with($candidate, $base.'/')) {
                return $dir;
            }

            $first ??= $dir;
        }

        if ($first !== null) {
            return $first;
        }

        if ($base !== null && self::hasInstalledJson($basePath.'/vendor')) {
            return rtrim($basePath, '/').'/vendor';
        }

        return dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 2);
    }

    private static function hasInstalledJson(string $vendorDir): bool
    {
        return is_file(rtrim($vendorDir, '/').'/composer/installed.json');
    }

    /** realpath where the directory exists, so a symlinked base still matches the loader's resolved key. */
    private static function normalize(string $path): string
    {
        $real = realpath($path);

        return rtrim($real === false ? $path : $real, '/');
    }
}
