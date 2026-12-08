<?php

/*
 * The `polyglot:rust-client` command (`composer polyglot:rust-client -- <crate dir>`): prove that what the Rust
 * emitter writes is a crate the Rust toolchain accepts as it stands.
 *
 * `<crate dir>` is a checkout of `splicewire/rust-connector`, which holds the hand-written runtime the generated code
 * calls. For each model of RustClientModels (`things`, `stress`, `flagship`) this copies the crate to a temporary
 * directory, replaces `src/api`, `MANIFEST.json` and `tests/conformance/table.rs` with the emitter's files exactly as
 * written, and runs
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
 * The wire replay (contract section 9) runs for each model that has a corpus (WireCorpusModels: `things` and
 * `flagship`). The model's frozen corpus is put in the crate's `conformance/cases/` in place of the one the crate
 * commits, and `cargo test --test conformance` has to run one test for each file of the corpus and replay every case
 * in it: the cases are counted here from the corpus files and there by the tests that compared them, and the two
 * counts have to agree. Two more controls show the replay can fail: one recorded path is changed, and the name of one
 * query argument is changed in a generated service. `stress` has no PHP client and so no corpus; its table is
 * formatted, linted and compiled like the others, and its replay tests are skipped by name.
 *
 * The crate's README and `src/lib.rs` show a caller using the services the crate commits, and `cargo test` compiles
 * those examples. They are written against RustClientModels::COMMITTED, so for any other model the tests run without
 * the doc examples (`cargo test --tests`). The generated code has none of its own, because every fence in a carried
 * description is marked `text`, and that is checked for every model: `cargo test --doc -- --list` has `rustdoc` name
 * each doc test it finds without running one, and none may be in `src/api/`. A control adds a doc comment with a Rust
 * fence to the generated module and the list has to name it. The crate's `examples/` call the committed model's
 * services too, and `cargo clippy --all-targets` compiles them, so they are left out of the copy for any other model.
 *
 * It needs `cargo` on the PATH and exits 2 naming the install when it is missing. It never writes to `<crate dir>`
 * except a build directory of its own, `target/splicewire-rust-proof` (under `CARGO_TARGET_DIR` when that is set).
 * The crate's own build directory is never the proof's: Cargo takes two copies of one package that share a build
 * directory for the same package, so a copy built there leaves binaries that `cargo test` in the crate then runs as
 * its own. `--model=<name>` keeps one model and can be given more than once; `--keep` leaves the temporary crates in
 * place and prints where.
 *
 * One proof runs at a time on a machine. A model's temporary crate is at one path, because Cargo builds a package
 * again for each path it is found at and keeps every build, so a new path for each run would fill the build
 * directory. A run therefore holds a lock for as long as it lasts, and a second run, from this checkout or another,
 * waits for it rather than change the files the first is building. The next run replaces a crate `--keep` left.
 */

use Splicewire\Beam\Codegen\Polyglot\Rust\TableWriter;
use Splicewire\Beam\Tests\Codegen\Polyglot\Conformance\WireCorpusModels;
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

foreach (['main.rs', 'replay.rs'] as $harness) {
    if (! is_file($crate.'/'.dirname(TableWriter::PATH).'/'.$harness)) {
        fwrite(STDERR, 'rust client: the checkout has no '.dirname(TableWriter::PATH)."/{$harness}, which the generated table is compiled beside.\n");
        exit(2);
    }
}

exec('cargo --version 2>&1', $cargoVersion, $cargoStatus);

if ($cargoStatus !== 0) {
    fwrite(STDERR, "rust client: `cargo` is not on the PATH. Install Rust (https://rustup.rs) and run this again.\n");
    exit(2);
}

$target = (getenv('CARGO_TARGET_DIR') ?: $crate.'/target').'/splicewire-rust-proof';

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

$lock = fopen(sys_get_temp_dir().'/splicewire-rust-proof.lock', 'c');

if ($lock === false) {
    fwrite(STDERR, 'rust client: the lock file could not be opened in '.sys_get_temp_dir().".\n");
    exit(2);
}

if (! flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDOUT, "waiting for another run of this proof to end\n");

    if (! flock($lock, LOCK_EX)) {
        fwrite(STDERR, "rust client: the lock was not taken.\n");
        exit(2);
    }
}

$failed = false;
$replay = 'cargo test --test conformance';
$doctests = 'cargo test --doc -- --list';

foreach ($models as $model) {
    $recorded = in_array($model, WireCorpusModels::NAMES, true);
    $steps = [
        'fmt' => ['cargo fmt --check', []],
        'clippy' => ['cargo clippy --all-targets -- -D warnings', []],
        'build' => ['cargo build', []],
        'test' => [match (true) {
            $model === RustClientModels::COMMITTED => 'cargo test',
            $recorded => 'cargo test --tests',
            // No corpus to replay: every other test runs, and the table has been compiled to get here.
            default => 'cargo test --tests -- --skip table::replays',
        }, []],
        ...($recorded ? ['replay' => [$replay.' -- --show-output', []]] : []),
        'doc' => ['cargo doc --no-deps', ['RUSTDOCFLAGS' => '-D warnings']],
        'doctest' => [$doctests, []],
    ];

    $files = RustClientModels::files($model);
    $work = sys_get_temp_dir().'/splicewire-rust-proof-'.$model;

    $remove($work);
    $copy($crate, $work);
    $work = (string) realpath($work);
    $remove($work.'/src/api');
    $remove($work.'/MANIFEST.json');
    $remove($work.'/'.TableWriter::PATH);
    $remove($work.'/conformance');

    if ($model !== RustClientModels::COMMITTED) {
        $remove($work.'/examples');
    }

    foreach ($files as $path => $bytes) {
        @mkdir(dirname($work.'/'.$path), 0777, true);
        file_put_contents($work.'/'.$path, $bytes);
    }

    $corpus = $recorded ? (glob(WireCorpusModels::dir($model).'/*.json') ?: []) : [];
    $cases = 0;

    foreach ($corpus as $domain) {
        @mkdir($work.'/conformance/cases', 0777, true);
        copy($domain, $work.'/conformance/cases/'.basename($domain));
        $cases += count(json_decode((string) file_get_contents($domain), true, 512, JSON_THROW_ON_ERROR)['cases']);
    }

    if ($recorded && $cases === 0) {
        fwrite(STDERR, "rust client: the model [{$model}] has no case in ".WireCorpusModels::dir($model).". Record it with `composer polyglot:wire-corpus`.\n");
        exit(2);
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
            $note = ' ('.array_sum(array_map(intval(...), $passed[1])).' passed'.($model === RustClientModels::COMMITTED ? ', the crate\'s doc examples among them' : ', without the crate\'s doc examples').($recorded ? '' : ' and without the replay, which has no corpus').')';
        }

        if ($step === 'replay') {
            // Two counts of one thing from two sides: the tests that ran and the cases they say they compared, against
            // the files and the cases counted from the corpus above.
            $ran = preg_match('/^test result: ok\. (\d+) passed; 0 failed; 0 ignored; 0 measured; 0 filtered out/m', $output, $passed) === 1 ? (int) $passed[1] : 0;
            preg_match_all('/^\S+: (\d+) cases replayed$/m', $output, $replayed);
            $compared = array_sum(array_map(intval(...), $replayed[1]));
            $note = sprintf(' (%d of %d domains, %d of %d cases, each the request the PHP client sent)', $ran, count($corpus), $compared, $cases);

            if ($status === 0 && ($ran !== count($corpus) || $compared !== $cases)) {
                $status = 1;
                $note .= ': the replay passed without comparing every case of the corpus';
            }
        }

        if ($step === 'doctest') {
            // The list ends with its own count, so a list that was never printed is not read as an empty one.
            $listed = preg_match('/^(\d+) tests?, \d+ benchmarks?$/m', $output, $total) === 1 ? (int) $total[1] : null;
            $generated = (int) preg_match_all('#^src/api/#m', $output);
            $note = sprintf(' (%s doc tests found, %d of them in src/api/)', $listed ?? 'no count of', $generated);

            if ($status === 0 && ($listed === null || $generated !== 0)) {
                $status = 1;
                $note .= $listed === null ? ': rustdoc printed no list' : ': a description was left as code rustdoc would run';
            }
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

    // Control 2b: a doc comment with a Rust fence in the generated module has to be in the list of doc tests. The
    // list names a test and does not run it.
    file_put_contents($module, $written."\n/// ```\n/// assert!(false);\n/// ```\npub fn never_run() {}\n");
    [$status, $output] = $run($work, $doctests);
    $doctestControl = $status === 0 && preg_match('#^src/api/mod\.rs - #m', $output) === 1;

    file_put_contents($module, $written);

    $problems = [
        ...($formatControl ? [] : ['fmt passed a mis-indented generated line']),
        ...($lintControl ? [] : ['clippy passed an unused function in src/api/mod.rs']),
        ...($doctestControl ? [] : ['the list of doc tests did not name a Rust fence added to src/api/mod.rs']),
    ];
    $shown = 'a mis-indented line fails fmt; an unused function fails clippy; a Rust fence in a doc comment is listed as a doc test';

    if ($recorded) {
        // Control 3: a recorded request that is not what the client sends has to fail the replay.
        $domain = $work.'/conformance/cases/'.basename($corpus[0]);
        $frozen = (string) file_get_contents($domain);
        $changed = preg_replace('/^( +"path": "[^"]+)"/m', '$1x"', $frozen, 1, $count);

        if ($count !== 1) {
            $problems[] = 'no recorded path was found to change in '.basename($domain);
        } else {
            file_put_contents($domain, $changed);
            [$status] = $run($work, $replay);
            file_put_contents($domain, $frozen);

            if ($status === 0) {
                $problems[] = 'the replay passed a recorded path the client does not send';
            }
        }

        // Control 4: a query argument the generated code sends under another name has to fail the replay.
        $renamed = null;

        foreach (glob($work.'/src/api/*.rs') ?: [] as $service) {
            $source = (string) file_get_contents($service);
            $other = preg_replace('/^(    request\.query(?:_opt|_or)?\("[^"]+)"/m', '$1x"', $source, 1, $count);

            if ($count === 1) {
                file_put_contents($service, $other);
                [$status] = $run($work, $replay);
                file_put_contents($service, $source);
                $renamed = $status !== 0;

                break;
            }
        }

        if ($renamed !== true) {
            $problems[] = $renamed === null ? 'no generated query argument was found to rename' : 'the replay passed a renamed query argument';
        }

        $shown .= '; a changed recorded path and a renamed query argument each fail the replay';
    }

    fwrite(STDOUT, sprintf("  %-7s %s\n", 'control', $problems === [] ? "ok ({$shown})" : 'FAILED ('.implode('; ', $problems).')'));

    if (! $recorded) {
        fwrite(STDOUT, sprintf("  %-7s %s\n", 'replay', 'none (the model has no PHP client to record; its table is formatted, linted and compiled)'));
    }

    $failed = $failed || $problems !== [];

    if ($keep) {
        fwrite(STDOUT, "  kept    {$work}\n");
    } else {
        $remove($work);
    }
}

fwrite(STDOUT, "\nrust client: ".($failed ? 'FAILED' : 'every model passes fmt, clippy, build, test and doc, no model has a doc test in its generated code, every model with a corpus replays it, and every control fails as it should')."\n");

exit($failed ? 1 : 0);
