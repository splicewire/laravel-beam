<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot\Rust;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The committed copy of what the Rust emitter writes for each model of {@see RustClientModels}, and how a fresh run
 * compares with it. This class only reads: `composer polyglot:rust-golden -- --write` is what writes the copy.
 *
 * `things` and `stress` are committed file by file under `Fixtures/rust-client/<model>/`, so a change to the emitter
 * shows as a diff a reviewer can read. `flagship` is committed as a digest for each path
 * (`Fixtures/rust-client/flagship.sha256.json`): its bytes are what `splicewire/rust-connector` commits, and a second
 * copy of them here would be read by no one.
 */
final class RustClientGolden
{
    public const DIR = __DIR__.'/../Fixtures/rust-client';

    /** The models committed as a digest for each path and not as files. */
    public const DIGESTED = ['flagship'];

    /**
     * What a fresh run writes for a model: path to bytes, or path to sha256 for a digested model.
     *
     * @return array<string, string>
     */
    public static function fresh(string $model): array
    {
        $files = RustClientModels::files($model);

        return in_array($model, self::DIGESTED, true)
            ? array_map(static fn (string $bytes): string => hash('sha256', $bytes), $files)
            : $files;
    }

    /**
     * The committed copy in the same form as {@see fresh()}, in path order. Empty when nothing is committed.
     *
     * @return array<string, string>
     */
    public static function committed(string $model): array
    {
        if (in_array($model, self::DIGESTED, true)) {
            $file = self::DIR."/{$model}.sha256.json";

            /** @var array<string, string> $digests */
            $digests = is_file($file) ? json_decode((string) file_get_contents($file), true, 4, JSON_THROW_ON_ERROR) : [];

            return $digests;
        }

        $root = self::DIR.'/'.$model;
        $files = [];

        if (! is_dir($root)) {
            return [];
        }

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                $files[substr($file->getPathname(), strlen($root) + 1)] = (string) file_get_contents($file->getPathname());
            }
        }

        ksort($files);

        return $files;
    }

    /**
     * How each path of a model stands: `unchanged`, `differs`, `missing` (not committed) or `orphan` (committed, and
     * no longer written).
     *
     * @return array<string, string>
     */
    public static function compare(string $model): array
    {
        $fresh = self::fresh($model);
        $committed = self::committed($model);
        $states = [];

        foreach ($fresh as $path => $bytes) {
            $states[$path] = match (true) {
                ! array_key_exists($path, $committed) => 'missing',
                $committed[$path] === $bytes => 'unchanged',
                default => 'differs',
            };
        }

        foreach (array_diff_key($committed, $fresh) as $path => $bytes) {
            $states[$path] = 'orphan';
        }

        ksort($states);

        return $states;
    }
}
