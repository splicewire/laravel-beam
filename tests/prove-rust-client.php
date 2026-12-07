<?php

/*
 * The `polyglot:rust-client` command (`composer polyglot:rust-client -- <crate dir>`): prove that what the Rust
 * emitter writes is a crate the Rust toolchain accepts as it stands.
 *
 * `<crate dir>` is a checkout of `splicewire/rust-connector`, which holds the hand-written runtime the generated code
 * calls. For each model of RustClientModels (`things`, `stress`, `flagship`) this copies the crate to a temporary
 * directory, replaces `src/api` and `MANIFEST.json` with the emitter's files exactly as written, and runs
 *
 *     cargo fmt --check
 *     cargo clippy --all-targets -- -D warnings
 *     cargo build
 *     cargo test
 *     RUSTDOCFLAGS="-D warnings" cargo doc --no-deps
 *
 * No formatter runs on the files first: `cargo fmt --check` passing is the proof that the committed bytes can be the
 * emitter's bytes. Two controls then show the checks can fail: one generated line is indented a column too far and
 * `cargo fmt --check` must refuse it (so `rustfmt` is not skipping the generated files), and an unused function is
 * added to `src/api/mod.rs` and Clippy must refuse it (so the generated module is compiled with warnings denied).
 *
 * The crate's README and `src/lib.rs` show a caller using the services the crate commits, and `cargo test` compiles
 * those examples. They are written against RustClientModels::COMMITTED, so for any other model the tests run without
 * the doc examples (`cargo test --tests`): the generated code has none of its own, because every fence in a carried
 * description is marked `text`.
 *
 * It needs `cargo` on the PATH and exits 2 naming the install when it is missing. It never writes to `<crate dir>`
 * except Cargo's own `target` directory (set `CARGO_TARGET_DIR` to put that elsewhere). `--model=<name>` keeps one
 * model and can be given more than once; `--keep` leaves the temporary crates in place and prints where.
 */

use Splicewire\Beam\Tests\Codegen\Polyglot\Rust\RustClientModels;

require __DIR__.'/../vendor/autoload.php';

$crate = null;
$models = [];
$keep = false;

foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--keep') {
        $keep = true;
    } elseif (str_starts_with($argument, '--model=')) {
        $models[] = substr($argument, 8);
    } elseif (! str_starts_with($argument, '--') && $crate === null) {
        $crate = $argument;
    } else {
        fwrite(STDERR, "rust client: unknown argument [{$argument}].\n");
        exit(2);
    }
}

$models = $models === [] ? RustClientModels::NAMES : $models;

foreach ($models as $model) {
    if (! in_array($model, RustClientModels::NAMES, true)) {
        fwrite(STDERR, "rust client: there is no model [{$model}]. The models are ".implode(', ', RustClientModels::NAMES).".\n");
        exit(2);
    }
}

if ($crate === null || ! is_file($crate.'/Cargo.toml') || ! is_dir($crate.'/src/runtime')) {
    fwrite(STDERR, "rust client: give a checkout of splicewire/rust-connector (the directory with Cargo.toml and src/runtime).\n");
    exit(2);
}

$crate = (string) realpath($crate);

exec('cargo --version 2>&1', $cargoVersion, $cargoStatus);

if ($cargoStatus !== 0) {
    fwrite(STDERR, "rust client: `cargo` is not on the PATH. Install Rust (https://rustup.rs) and run this again.\n");
    exit(2);
}

$target = getenv('CARGO_TARGET_DIR') ?: $crate.'/target';

foreach (['cargo --version', 'rustc --version', 'rustfmt --version', 'cargo clippy --version'] as $tool) {
    exec($tool.' 2>&1', $toolOutput, $toolStatus);

    if ($toolStatus !== 0) {
        fwrite(STDERR, "rust client: `{$tool}` failed. The proof needs rustfmt and clippy: `rustup component add rustfmt clippy`.\n");
        exit(2);
    }

    fwrite(STDOUT, trim((string) end($toolOutput))."\n");
}

/** Run one command in a crate and return its status and its output with no absolute path in it. */
$run = static function (string $directory, string $command, array $environment = []) use ($crate, $target): array {
    $prefix = '';

    foreach (['CARGO_TARGET_DIR' => $target, 'CARGO_TERM_COLOR' => 'never'] + $environment as $name => $value) {
        $prefix .= $name.'='.escapeshellarg($value).' ';
    }

    exec('cd '.escapeshellarg($directory).' && '.$prefix.$command.' 2>&1', $output, $status);

    return [$status, str_replace([$directory, $target, $crate], ['<work>', '<target>', '<crate>'], implode("\n", $output))];
};

$copy = static function (string $from, string $to) use (&$copy): void {
    @mkdir($to, 0777, true);

    foreach (scandir($from) ?: [] as $entry) {
        if (in_array($entry, ['.', '..', '.git', 'target'], true)) {
            continue;
        }

        is_dir($from.'/'.$entry) ? $copy($from.'/'.$entry, $to.'/'.$entry) : copy($from.'/'.$entry, $to.'/'.$entry);
    }
};

$remove = static function (string $path) use (&$remove): void {
    if (is_link($path) || is_file($path)) {
        unlink($path);

        return;
    }

    if (! is_dir($path)) {
        return;
    }

    foreach (scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            $remove($path.'/'.$entry);
        }
    }

    rmdir($path);
};

$failed = false;

foreach ($models as $model) {
    $steps = [
        'fmt' => ['cargo fmt --check', []],
        'clippy' => ['cargo clippy --all-targets -- -D warnings', []],
        'build' => ['cargo build', []],
        'test' => [$model === RustClientModels::COMMITTED ? 'cargo test' : 'cargo test --tests', []],
        'doc' => ['cargo doc --no-deps', ['RUSTDOCFLAGS' => '-D warnings']],
    ];

    $files = RustClientModels::files($model);
    $work = sys_get_temp_dir().'/splicewire-rust-proof-'.$model;

    $remove($work);
    $copy($crate, $work);
    $work = (string) realpath($work);
    $remove($work.'/src/api');
    $remove($work.'/MANIFEST.json');

    foreach ($files as $path => $bytes) {
        @mkdir(dirname($work.'/'.$path), 0777, true);
        file_put_contents($work.'/'.$path, $bytes);
    }

    $library = (string) file_get_contents($work.'/src/lib.rs');

    if (! str_contains($library, "\npub mod api;\n")) {
        if (substr_count($library, "\npub mod runtime;\n") !== 1) {
            fwrite(STDERR, "rust client: src/lib.rs has no `pub mod runtime;` line to put `pub mod api;` before.\n");
            exit(2);
        }

        file_put_contents($work.'/src/lib.rs', str_replace("\npub mod runtime;\n", "\npub mod api;\npub mod runtime;\n", $library));
    }

    $digest = hash_init('sha256');

    foreach ($files as $path => $bytes) {
        hash_update($digest, $path."\0".$bytes."\0");
    }

    fwrite(STDOUT, sprintf("\n%s: %d files, %d bytes, sha256 %s\n", $model, count($files), array_sum(array_map(strlen(...), $files)), hash_final($digest)));

    foreach ($steps as $step => [$command, $environment]) {
        [$status, $output] = $run($work, $command, $environment);
        $note = '';

        if ($step === 'test' && preg_match_all('/^test result: ok\. (\d+) passed/m', $output, $passed) > 0) {
            $note = ' ('.array_sum(array_map(intval(...), $passed[1])).' passed'.($model === RustClientModels::COMMITTED ? ', the crate\'s doc examples among them' : ', without the crate\'s doc examples').')';
        }

        fwrite(STDOUT, sprintf("  %-7s %s%s\n", $step, $status === 0 ? 'ok' : 'FAILED', $note));

        if ($status !== 0) {
            $failed = true;
            fwrite(STDOUT, preg_replace('/^/m', '    | ', $output)."\n");
        }
    }

    // Control 1: a generated line indented one column too far has to fail the format check.
    $module = $work.'/src/api/mod.rs';
    $written = (string) file_get_contents($module);
    file_put_contents($module, preg_replace('/^pub mod /m', ' pub mod ', $written, 1));
    [$status] = $run($work, 'cargo fmt --check');
    $formatControl = $status !== 0;

    // Control 2: an unused function in the generated module has to fail Clippy with warnings denied.
    file_put_contents($module, $written."\nfn never_called() {}\n");
    [$status] = $run($work, 'cargo clippy --all-targets -- -D warnings');
    $lintControl = $status !== 0;

    file_put_contents($module, $written);

    fwrite(STDOUT, sprintf(
        "  %-7s %s\n",
        'control',
        $formatControl && $lintControl
            ? 'ok (a mis-indented line fails fmt; an unused function fails clippy)'
            : 'FAILED ('.($formatControl ? '' : 'fmt passed a mis-indented generated line; ').($lintControl ? '' : 'clippy passed an unused function in src/api/mod.rs').')',
    ));

    $failed = $failed || ! $formatControl || ! $lintControl;

    if ($keep) {
        fwrite(STDOUT, "  kept    {$work}\n");
    } else {
        $remove($work);
    }
}

fwrite(STDOUT, "\nrust client: ".($failed ? 'FAILED' : 'every model passes fmt, clippy, build, test and doc, and both controls fail as they should')."\n");

exit($failed ? 1 : 0);
