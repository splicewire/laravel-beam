<?php

/*
 * The `polyglot:go-golden` command (`composer polyglot:go-golden`, then `-- --write`): run the Go emitter over the
 * models of GoClientModels and print how each file stands against the committed copy under
 * tests/Codegen/Polyglot/Fixtures/go-client. Only --write writes. The verification half is
 * tests/Codegen/Polyglot/Go/GoClientGoldenTest.php, which never writes.
 *
 * Regenerate only after reading what changed, and after `composer polyglot:go-client -- <module dir>` has passed on
 * the new bytes: the copy says what the emitter writes, the proof says the Go toolchain accepts it. A change here is
 * a change to `splicewire/go-connector`'s committed source the next time it is adopted.
 */

use Splicewire\Beam\Tests\Codegen\Polyglot\Go\GoClientGolden;
use Splicewire\Beam\Tests\Codegen\Polyglot\Go\GoClientModels;

require __DIR__.'/../vendor/autoload.php';

$write = in_array('--write', $argv, true);
$changed = 0;

foreach (GoClientModels::NAMES as $model) {
    $states = GoClientGolden::compare($model);
    $fresh = GoClientGolden::fresh($model);
    $digested = in_array($model, GoClientGolden::DIGESTED, true);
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
        @mkdir(GoClientGolden::DIR, 0777, true);
        file_put_contents(GoClientGolden::DIR."/{$model}.sha256.json", json_encode($fresh, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");

        continue;
    }

    foreach ($moved as $path => $state) {
        $file = GoClientGolden::DIR."/{$model}/{$path}";

        if ($state === 'orphan') {
            unlink($file);

            continue;
        }

        @mkdir(dirname($file), 0777, true);
        file_put_contents($file, $fresh[$path]);
    }
}

if ($changed === 0) {
    fwrite(STDOUT, "go golden: unchanged\n");
    exit(0);
}

if (! $write) {
    fwrite(STDOUT, "go golden: {$changed} files differ; run with --write to write them\n");
    exit(1);
}

fwrite(STDOUT, "go golden: wrote {$changed} files under tests/Codegen/Polyglot/Fixtures/go-client\n");
exit(0);
