<?php

/*
 * The `polyglot:rust-golden` command (`composer polyglot:rust-golden`, then `-- --write`): run the Rust emitter over
 * the models of RustClientModels and print how each file stands against the committed copy under
 * tests/Codegen/Polyglot/Fixtures/rust-client. Only --write writes. The verification half is
 * tests/Codegen/Polyglot/Rust/RustClientGoldenTest.php, which never writes.
 *
 * Regenerate only after reading what changed, and after `composer polyglot:rust-client -- <crate dir>` has passed on
 * the new bytes: the copy says what the emitter writes, the proof says the Rust toolchain accepts it. A change here is
 * a change to `splicewire/rust-connector`'s committed source the next time it is adopted.
 */

use Splicewire\Beam\Tests\Codegen\Polyglot\Rust\RustClientGolden;
use Splicewire\Beam\Tests\Codegen\Polyglot\Rust\RustClientModels;

require __DIR__.'/../vendor/autoload.php';

$write = in_array('--write', $argv, true);
$changed = 0;

foreach (RustClientModels::NAMES as $model) {
    $states = RustClientGolden::compare($model);
    $fresh = RustClientGolden::fresh($model);
    $digested = in_array($model, RustClientGolden::DIGESTED, true);
    $moved = array_filter($states, static fn (string $state): bool => $state !== 'unchanged');

    fwrite(STDOUT, sprintf("%s: %d of %d files unchanged\n", $model, count($states) - count($moved), count($states)));

    foreach ($moved as $path => $state) {
        $digest = array_key_exists($path, $fresh) ? ' (fresh sha256 '.($digested ? $fresh[$path] : hash('sha256', $fresh[$path])).')' : '';
        fwrite(STDOUT, "  {$state} {$path}{$digest}\n");
    }

    $changed += count($moved);

    if (! $write || $moved === []) {
        continue;
    }

    if ($digested) {
        @mkdir(RustClientGolden::DIR, 0777, true);
        file_put_contents(RustClientGolden::DIR."/{$model}.sha256.json", json_encode($fresh, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");

        continue;
    }

    foreach ($moved as $path => $state) {
        $file = RustClientGolden::DIR."/{$model}/{$path}";

        if ($state === 'orphan') {
            unlink($file);

            continue;
        }

        @mkdir(dirname($file), 0777, true);
        file_put_contents($file, $fresh[$path]);
    }
}

if ($changed === 0) {
    fwrite(STDOUT, "rust golden: unchanged\n");
    exit(0);
}

if (! $write) {
    fwrite(STDOUT, "rust golden: {$changed} files differ; run with --write to write them\n");
    exit(1);
}

fwrite(STDOUT, "rust golden: wrote {$changed} files under tests/Codegen/Polyglot/Fixtures/rust-client\n");
exit(0);
