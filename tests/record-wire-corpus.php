<?php

/*
 * The `polyglot:wire-corpus` command (`composer polyglot:wire-corpus -- --autoload=<vendor/autoload.php>`, then
 * `--write`): record the wire corpus of the Go and Rust client contract, section 9.
 *
 * For each model of WireCorpusModels (`things`, `flagship`) it writes the model's cases from its surface, calls the
 * model's generated PHP client with every case, and keeps the request each call sent. The result is one
 * `<Domain>.json` per service under tests/Codegen/Polyglot/Fixtures/conformance/<model>. Go and Rust replay those
 * files: each sends every case through its own generated client and must send the request recorded here.
 *
 * Only --write writes. Without it the command records again, compares with the committed files and exits 1 naming
 * each case that differs, so it is also how to ask whether the committed corpus is still what PHP sends. The test of
 * the committed files is tests/Codegen/Polyglot/Conformance/WireCorpusTest.php, which records nothing and never
 * writes.
 *
 * The PHP client needs Saloon and the hand-written connector of `splicewire/laravel-connector`, which this package
 * does not install. `--autoload=` names a Composer autoloader that has both: a `splicewire/splicewire-app` checkout's
 * `vendor/autoload.php` does. The calls run in a second process under that autoloader
 * (resources/polyglot-record-wire-corpus-child.php), with the model's generated client loaded ahead of the installed one. Nothing
 * is sent anywhere: the client's HTTP handler is replaced by one that keeps the request and answers `200`.
 *
 * It exits 2, naming what is missing, without the autoloader or a class the client needs. It never skips a model and
 * never writes part of a corpus: a case the PHP client could not be called with is an error, listed by id.
 * `--model=<name>` keeps one model and can be given more than once.
 */

use Splicewire\Beam\Codegen\Polyglot\Conformance\Corpus;
use Splicewire\Beam\Codegen\Polyglot\Conformance\CorpusRecording;
use Splicewire\Beam\Codegen\Polyglot\Conformance\WireCase;
use Splicewire\Beam\Tests\Codegen\Polyglot\Conformance\WireCorpusModels;

require __DIR__.'/../vendor/autoload.php';

$autoload = null;
$models = [];
$write = false;

foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--write') {
        $write = true;
    } elseif (str_starts_with($argument, '--model=')) {
        $models[] = substr($argument, 8);
    } elseif (str_starts_with($argument, '--autoload=')) {
        $autoload = substr($argument, 11);
    } else {
        fwrite(STDERR, "wire corpus: unknown argument [{$argument}].\n");
        exit(2);
    }
}

$models = $models === [] ? WireCorpusModels::NAMES : $models;

foreach ($models as $model) {
    if (! in_array($model, WireCorpusModels::NAMES, true)) {
        fwrite(STDERR, "wire corpus: there is no model [{$model}]. The models are ".implode(', ', WireCorpusModels::NAMES).".\n");
        exit(2);
    }
}

if ($autoload === null || ! is_file($autoload)) {
    fwrite(STDERR, "wire corpus: give --autoload=<vendor/autoload.php> of an install that has Saloon and splicewire/laravel-connector\n");
    fwrite(STDERR, "(a splicewire/splicewire-app checkout has both). The PHP client cannot be called without them.\n");
    exit(2);
}

$autoload = (string) realpath($autoload);
$work = sys_get_temp_dir().'/splicewire-wire-corpus-'.getmypid();

$remove = static function (string $path) use (&$remove): void {
    if (is_dir($path) && ! is_link($path)) {
        foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
            $remove($path.'/'.$entry);
        }

        rmdir($path);
    } elseif (file_exists($path)) {
        unlink($path);
    }
};

$failed = 0;
$differ = 0;
$wrote = 0;

foreach ($models as $model) {
    $sets = WireCorpusModels::sets($model);
    $cases = array_merge(...array_map(static fn ($set): array => $set->cases, $sets));
    $client = "{$work}/{$model}/client";
    $support = "{$work}/{$model}/support";

    foreach ([$client => WireCorpusModels::phpClient($model), $support => WireCorpusModels::support($model)] as $root => $files) {
        @mkdir($root, 0777, true);

        foreach ($files as $path => $source) {
            @mkdir(dirname("{$root}/{$path}"), 0777, true);
            file_put_contents("{$root}/{$path}", $source);
        }
    }

    $job = "{$work}/{$model}/job.json";
    $out = "{$work}/{$model}/out.json";

    file_put_contents($job, json_encode([
        'autoload' => $autoload,
        'client' => $client,
        'support' => $support,
        'recorder' => (string) realpath(__DIR__.'/../src/Codegen/Polyglot/Conformance/WireRecorder.php'),
        'baseUrl' => Corpus::BASE_URL,
        'token' => Corpus::TOKEN,
        'guestToken' => Corpus::GUEST_TOKEN,
        'cases' => array_map(static fn (WireCase $case): array => $case->job(), $cases),
        'out' => $out,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));

    $process = proc_open([PHP_BINARY, CorpusRecording::CHILD, $job], [1 => STDOUT, 2 => STDERR], $pipes);
    $status = is_resource($process) ? proc_close($process) : 1;

    if ($status === 2) {
        $remove($work);
        exit(2);
    }

    if ($status !== 0 || ! is_file($out)) {
        fwrite(STDERR, "wire corpus: {$model}: the recording process stopped with status {$status} and wrote no result.\n");
        $remove($work);
        exit(1);
    }

    $results = get_object_vars(json_decode((string) file_get_contents($out), false, 512, JSON_THROW_ON_ERROR));
    $expects = [];
    $errors = [];

    foreach ($cases as $case) {
        $result = $results[$case->id()] ?? null;

        if (is_object($result) && property_exists($result, 'expect')) {
            $expects[$case->id()] = $result->expect;
        } else {
            $errors[] = $case->id().': '.(is_object($result) && property_exists($result, 'error') ? $result->error : 'the recording process returned nothing');
        }
    }

    if ($errors !== []) {
        fwrite(STDOUT, sprintf("%s: %d of %d cases could not be recorded\n", $model, count($errors), count($cases)));

        foreach ($errors as $error) {
            fwrite(STDOUT, "  {$error}\n");
        }

        $failed += count($errors);

        continue;
    }

    $dir = WireCorpusModels::dir($model);
    $fresh = [];

    foreach ($sets as $set) {
        $fresh[Corpus::file($set->domain)] = [$set->domain, Corpus::encode($set, $expects)];
    }

    $lines = [];
    $changed = [];

    foreach ($fresh as $file => [$domain, $text]) {
        if (! is_file("{$dir}/{$file}")) {
            $lines[] = "{$file}: not committed";
            $changed[] = $file;
        } elseif (($found = Corpus::differences($domain, (string) file_get_contents("{$dir}/{$file}"), $text)) !== []) {
            $lines = [...$lines, ...$found];
            $changed[] = $file;
        }
    }

    $stale = array_values(array_diff(array_map('basename', glob("{$dir}/*.json") ?: []), array_keys($fresh)));

    foreach ($stale as $file) {
        $lines[] = "{$file}: committed, and no service has that name now";
    }

    fwrite(STDOUT, sprintf("%s: %d cases in %d files, %d lines differ from the committed corpus\n", $model, count($cases), count($fresh), count($lines)));

    foreach ($lines as $line) {
        fwrite(STDOUT, "  {$line}\n");
    }

    $differ += count($lines);

    if (! $write) {
        continue;
    }

    @mkdir($dir, 0777, true);

    foreach ($changed as $file) {
        file_put_contents("{$dir}/{$file}", $fresh[$file][1]);
    }

    foreach ($stale as $file) {
        unlink("{$dir}/{$file}");
    }

    $wrote += count($changed) + count($stale);
}

$remove($work);

if ($failed > 0) {
    fwrite(STDOUT, "wire corpus: {$failed} cases could not be recorded; nothing was written for their models\n");
    exit(1);
}

if ($differ === 0) {
    fwrite(STDOUT, "wire corpus: the committed corpus is what the PHP client sends\n");
    exit(0);
}

if (! $write) {
    fwrite(STDOUT, "wire corpus: {$differ} lines differ; run with --write to write them\n");
    exit(1);
}

fwrite(STDOUT, "wire corpus: wrote or removed {$wrote} files under tests/Codegen/Polyglot/Fixtures/conformance\n");
exit(0);
