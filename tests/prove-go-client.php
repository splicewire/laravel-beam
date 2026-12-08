<?php

/*
 * The `polyglot:go-client` command (`composer polyglot:go-client -- <module dir>`): prove that what the Go emitter
 * writes is a package the Go toolchain accepts as it stands, and that it sends and reads what it should.
 *
 * `<module dir>` is a checkout of `splicewire/go-connector`, which holds the hand-written runtime the generated code
 * calls and the hand-written replay the generated table is compiled beside. For each model of GoClientModels
 * (`things`, `stress`, `flagship`) this copies the module to a temporary directory, replaces `api/`, `MANIFEST.json`
 * and `conformance/table_test.go` with the emitter's files exactly as written, and runs, on each Go the client builds
 * on,
 *
 *     gofmt -l .
 *     go build ./...
 *     go vet ./...
 *     go test -count=1 ./...
 *
 * The Go versions are the one on the PATH and the module's minimum (the `go` line of its `go.mod`), which the `go`
 * command fetches once and keeps. No formatter runs on the files first: `gofmt -l` listing nothing is the proof that
 * the committed bytes can be the emitter's bytes. Each Go formats with its own `gofmt`.
 *
 * The wire replay (contract section 9) runs for each model that has a corpus (WireCorpusModels: `things` and
 * `flagship`). The model's frozen corpus is put in the module's `conformance/cases/` in place of the one the module
 * commits, and `go test -v ./conformance/` has to pass one subtest for each file of the corpus and one for each case
 * in it: the files and the cases are counted here from the corpus and there by the subtests that passed, and the
 * counts have to agree. `stress` has no PHP client and so no corpus; its table is formatted, vetted and compiled like
 * the others, and its replay is skipped by name.
 *
 * The module commits the corpus of GoClientModels::COMMITTED, which its own `go test` replays. Before anything is
 * built, the checkout's `conformance/cases/` has to hold the files of that model's frozen corpus, byte for byte, and
 * nothing else. A checkout that holds other cases than the ones recorded here fails the proof, whatever is built
 * after.
 *
 * `stress` is the model built by hand for the branches no API reaches, and compiling it says nothing about what those
 * branches send. Its behaviour tests (tests/Codegen/Polyglot/Go/behaviour/stress_test.go) are put beside the
 * generated package and call it through a recorder: `go test ./api/` has to pass one test for each test the file
 * holds, counted here from the file and there by the tests that ran.
 *
 * Controls then show the checks can fail, on each Go: one generated line is indented a column too far and `gofmt -l`
 * must list its file (so `gofmt` is not skipping the generated files); a struct with one JSON key on two fields is
 * added to `api/client.go` and `go vet` must refuse it; a name nothing declares is added and `go build` must refuse
 * it; a name nothing declares is added to the generated table and `go vet` must refuse it (`go build` leaves a test
 * file out, so this is what shows the table is compiled); for `stress` one default the generated code sends is changed
 * and the behaviour tests must fail; and for a model with a corpus one recorded path is changed, and the name of one
 * query argument is changed in a generated service, and each must fail the replay on a case, with the difference
 * named.
 *
 * The module holds two things written against the services GoClientModels::COMMITTED has: `example_test.go` at its
 * root, which `go test` compiles and runs, and the programs of `examples/`, which `go build` compiles. Both are left
 * out of the copy for any other model. The build step says how many programs it compiled, counted by `go list`.
 *
 * It needs `go` on the PATH and exits 2 naming the install when it is missing. It never writes to `<module dir>`;
 * what it compiles is kept in Go's own build cache. Every command runs with the module proxy off: the module depends
 * on nothing but the standard library, and a build that reached for anything else would fail here. `--model=<name>`
 * keeps one model and can be given more than once; `--keep` leaves the temporary modules in place and prints where.
 *
 * Each run copies the module into a directory of its own, named with twelve random characters, and removes that
 * directory and nothing else when it ends. Two runs at once, from this checkout or another, share no file, and a
 * later run leaves what `--keep` left.
 */

use Splicewire\Beam\Codegen\Polyglot\Go\TableWriter;
use Splicewire\Beam\Tests\Codegen\Polyglot\Conformance\WireCorpusModels;
use Splicewire\Beam\Tests\Codegen\Polyglot\Go\GoClientModels;

require __DIR__.'/../vendor/autoload.php';

// The last release of the line the module's `go.mod` names as its minimum.
$floor = 'go1.22.12';

// What the module's root holds that names the services of the committed model: a file of examples and a directory of
// programs.
$committedOnly = ['example_test.go', 'examples'];

$behaviour = __DIR__.'/Codegen/Polyglot/Go/behaviour/stress_test.go';

$module = null;
$models = [];
$keep = false;

foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--keep') {
        $keep = true;
    } elseif (str_starts_with($argument, '--model=')) {
        $models[] = substr($argument, 8);
    } elseif (! str_starts_with($argument, '--') && $module === null) {
        $module = $argument;
    } else {
        fwrite(STDERR, "go client: unknown argument [{$argument}].\n");
        exit(2);
    }
}

$models = $models === [] ? GoClientModels::NAMES : $models;

foreach ($models as $model) {
    if (! in_array($model, GoClientModels::NAMES, true)) {
        fwrite(STDERR, "go client: there is no model [{$model}]. The models are ".implode(', ', GoClientModels::NAMES).".\n");
        exit(2);
    }
}

if ($module === null || ! is_file($module.'/go.mod') || ! is_dir($module.'/runtime')) {
    fwrite(STDERR, "go client: give a checkout of splicewire/go-connector (the directory with go.mod and runtime).\n");
    exit(2);
}

$module = (string) realpath($module);

// Where the replay lives in the module: the generated table, the hand-written harness and the recorded cases.
$conformance = dirname(TableWriter::PATH);
$replay = "go test -count=1 -v ./{$conformance}/";

if (! is_file("{$module}/{$conformance}/replay_test.go")) {
    fwrite(STDERR, "go client: the checkout has no {$conformance}/replay_test.go, which the generated table is compiled beside.\n");
    exit(2);
}

if (preg_match('/^go (\d+\.\d+)(?:\.\d+)?$/m', (string) file_get_contents($module.'/go.mod'), $minimum) !== 1 || ! str_starts_with($floor, 'go'.$minimum[1].'.')) {
    fwrite(STDERR, 'go client: go.mod says `go '.($minimum[1] ?? '?')."`, and this proof builds on {$floor} as the module's minimum. Bring the two into step.\n");
    exit(2);
}

exec('go version 2>&1', $goVersion, $goStatus);

if ($goStatus !== 0) {
    fwrite(STDERR, "go client: `go` is not on the PATH. Install Go (https://go.dev/dl) and run this again.\n");
    exit(2);
}

/** @var array<string, array{string, string}> $toolchains The `GOTOOLCHAIN` to run with and its `gofmt`, by Go version. */
$toolchains = [];

foreach (['local', $floor] as $toolchain) {
    $lines = [];
    exec('cd '.escapeshellarg($module).' && GOTOOLCHAIN='.escapeshellarg($toolchain).' GOWORK=off GOFLAGS= go env GOVERSION GOROOT 2>&1', $lines, $status);

    if ($status !== 0 || count($lines) !== 2 || ! is_file($lines[1].'/bin/gofmt')) {
        fwrite(STDERR, $toolchain === 'local'
            ? "go client: `go env GOVERSION GOROOT` did not name a Go with a `gofmt` beside it:\n".implode("\n", $lines)."\n"
            : "go client: {$floor}, the module's minimum, is not here. `GOTOOLCHAIN={$floor} go version` fetches it once; run that and then this again.\n");
        exit(2);
    }

    if (! array_key_exists($lines[0], $toolchains)) {
        $toolchains[$lines[0]] = [$toolchain, $lines[1].'/bin/gofmt'];
        fwrite(STDOUT, $lines[0].($toolchain === 'local' ? ' (the Go on the PATH)' : " (the module's minimum, go {$minimum[1]})")."\n");
    }
}

/** Run one command in a module with one Go and return its status and its output with no absolute path in it. */
$run = static function (string $directory, string $toolchain, string $command) use ($module): array {
    $prefix = '';

    foreach (['GOTOOLCHAIN' => $toolchain, 'GOWORK' => 'off', 'GOFLAGS' => '', 'GOPROXY' => 'off'] as $name => $value) {
        $prefix .= $name.'='.escapeshellarg($value).' ';
    }

    exec('cd '.escapeshellarg($directory).' && '.$prefix.$command.' 2>&1', $output, $status);

    return [$status, str_replace([$directory, $module], ['<work>', '<module>'], implode("\n", $output))];
};

$copy = static function (string $from, string $to) use (&$copy): void {
    @mkdir($to, 0777, true);

    foreach (scandir($from) ?: [] as $entry) {
        if (in_array($entry, ['.', '..', '.git'], true)) {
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

/** Change a file, run a check that has to fail on the change, and put the file back. */
$refuses = static function (string $file, string $changed, callable $check): bool {
    $written = (string) file_get_contents($file);
    file_put_contents($file, $changed);
    $refused = $check();
    file_put_contents($file, $written);

    return $refused;
};

$failed = false;

// The module commits the corpus of the committed model: the same files, byte for byte, and nothing else.
$frozen = [];

foreach (glob(WireCorpusModels::dir(GoClientModels::COMMITTED).'/*.json') ?: [] as $file) {
    $frozen[basename($file)] = (string) file_get_contents($file);
}

if ($frozen === []) {
    fwrite(STDERR, 'go client: the model ['.GoClientModels::COMMITTED.'] has no corpus in '.WireCorpusModels::dir(GoClientModels::COMMITTED).". Record it with `composer polyglot:wire-corpus`.\n");
    exit(2);
}

$committed = [];

foreach (is_dir("{$module}/{$conformance}/cases") ? (scandir("{$module}/{$conformance}/cases") ?: []) : [] as $entry) {
    if ($entry !== '.' && $entry !== '..') {
        $committed[$entry] = is_file("{$module}/{$conformance}/cases/{$entry}") ? (string) file_get_contents("{$module}/{$conformance}/cases/{$entry}") : null;
    }
}

$strays = [];

foreach ($frozen as $name => $bytes) {
    if (! array_key_exists($name, $committed)) {
        $strays[] = "{$name} is not there";
    } elseif ($committed[$name] !== $bytes) {
        $strays[] = "{$name} is not the bytes that were recorded";
    }
}

foreach (array_keys(array_diff_key($committed, $frozen)) as $name) {
    $strays[] = "{$name} is no file of the corpus";
}

fwrite(STDOUT, sprintf("\n%s/cases of the checkout: %s\n", $conformance, $strays === []
    ? sprintf('ok (the %d files of the frozen corpus of %s, byte for byte, and nothing else)', count($frozen), GoClientModels::COMMITTED)
    : sprintf("FAILED (not the frozen corpus of %s, which is in tests/Codegen/Polyglot/Fixtures/conformance/%s)\n  | %s", GoClientModels::COMMITTED, GoClientModels::COMMITTED, implode("\n  | ", $strays))));

$failed = $strays !== [];

// This run's own directory: `mkdir` fails on a path that exists, so no run is given another's.
$root = sys_get_temp_dir().'/splicewire-go-proof-'.bin2hex(random_bytes(6));

if (! mkdir($root, 0700)) {
    fwrite(STDERR, "go client: the directory {$root} could not be made.\n");
    exit(2);
}

$root = (string) realpath($root);

foreach ($models as $model) {
    $behaves = $model === 'stress';
    $recorded = in_array($model, WireCorpusModels::NAMES, true);
    $files = GoClientModels::files($model);
    $work = $root.'/'.$model;

    $copy($module, $work);
    $work = (string) realpath($work);
    $remove($work.'/api');
    $remove($work.'/MANIFEST.json');
    $remove($work.'/'.TableWriter::PATH);
    $remove("{$work}/{$conformance}/cases");

    if ($model !== GoClientModels::COMMITTED) {
        foreach ($committedOnly as $example) {
            $remove($work.'/'.$example);
        }
    }

    foreach ($files as $path => $bytes) {
        @mkdir(dirname($work.'/'.$path), 0777, true);
        file_put_contents($work.'/'.$path, $bytes);
    }

    $corpus = $recorded ? (glob(WireCorpusModels::dir($model).'/*.json') ?: []) : [];
    $cases = 0;

    foreach ($corpus as $domain) {
        @mkdir("{$work}/{$conformance}/cases", 0777, true);
        copy($domain, "{$work}/{$conformance}/cases/".basename($domain));
        $cases += count(json_decode((string) file_get_contents($domain), true, 512, JSON_THROW_ON_ERROR)['cases']);
    }

    if ($recorded && $cases === 0) {
        fwrite(STDERR, "go client: the model [{$model}] has no case in ".WireCorpusModels::dir($model).". Record it with `composer polyglot:wire-corpus`.\n");
        $remove($root);
        exit(2);
    }

    $tests = 0;

    if ($behaves) {
        copy($behaviour, $work.'/api/stress_test.go');
        $tests = (int) preg_match_all('/^func Test/m', (string) file_get_contents($behaviour));
    }

    $digest = hash_init('sha256');

    foreach ($files as $path => $bytes) {
        hash_update($digest, $path."\0".$bytes."\0");
    }

    fwrite(STDOUT, sprintf("\n%s: %d files, %d bytes, sha256 %s\n", $model, count($files), array_sum(array_map(strlen(...), $files)), hash_final($digest)));

    foreach ($toolchains as $version => [$toolchain, $gofmt]) {
        $steps = [
            'fmt' => escapeshellarg($gofmt).' -l .',
            'build' => 'go build ./...',
            'vet' => 'go vet ./...',
            // With no corpus there is nothing to replay: every other test runs, and the table is compiled to run them.
            'test' => 'go test -count=1 -v '.($recorded ? '' : "-skip '^TestReplay$' ").'./...',
            ...($recorded ? ['replay' => $replay] : []),
            ...($behaves ? ['behaves' => 'go test -count=1 -v ./api/'] : []),
        ];

        fwrite(STDOUT, "  {$version}\n");

        foreach ($steps as $step => $command) {
            [$status, $output] = $run($work, $toolchain, $command);
            $note = '';

            // `gofmt -l` lists the files it would change and exits 0 whether or not it lists any.
            if ($step === 'fmt' && $status === 0 && $output !== '') {
                $status = 1;
            }

            if ($step === 'build') {
                // The programs of `examples/` are the packages named `main` there, counted in the copy that was built.
                $programs = is_dir($work.'/examples') ? (int) preg_match_all('/^main$/m', $run($work, $toolchain, "go list -f '{{.Name}}' ./examples/...")[1]) : 0;
                $note = $model === GoClientModels::COMMITTED
                    ? sprintf(' (%d %s of examples/ among what is built)', $programs, $programs === 1 ? 'program' : 'programs')
                    : ' (without the programs of examples/, which name services of the committed client)';
            }

            if ($step === 'test') {
                $note = ' ('.preg_match_all('/^--- PASS: /m', $output).' passed'.($model === GoClientModels::COMMITTED ? ', the module\'s example of the generated client among them' : ', without the module\'s example of the committed client').($recorded ? '' : ' and without the replay, which has no corpus').')';
            }

            if ($step === 'replay') {
                // Two counts of one thing from two sides: the subtests that passed, one for each file and one for each
                // case, against the files and the cases counted from the corpus above.
                $domains = (int) preg_match_all('/^ {4}--- PASS: TestReplay\/[^\/\s]+ \(/m', $output);
                $compared = (int) preg_match_all('/^ {8}--- PASS: TestReplay\/[^\/\s]+\/[^\/\s]+ \(/m', $output);
                $note = sprintf(' (%d of %d domains, %d of %d cases, each the request the PHP client sent)', $domains, count($corpus), $compared, $cases);

                if ($status === 0 && ($domains !== count($corpus) || $compared !== $cases)) {
                    $status = 1;
                    $note .= ': the replay passed without comparing every case of the corpus';
                }
            }

            if ($step === 'behaves') {
                // Two counts of one thing from two sides: the tests the file holds and the tests that passed.
                $passed = (int) preg_match_all('/^--- PASS: Test/m', $output);
                $note = sprintf(' (%d of %d behaviour tests of the generated package)', $passed, $tests);

                if ($status === 0 && ($tests === 0 || $passed !== $tests)) {
                    $status = 1;
                    $note .= ': the tests passed without running every test of the file';
                }
            }

            fwrite(STDOUT, sprintf("    %-7s %s%s\n", $step, $status === 0 ? 'ok' : 'FAILED', $note));

            if ($status !== 0) {
                $failed = true;
                $shown = implode("\n", array_filter(explode("\n", $output), static fn (string $line): bool => preg_match('/^(=== (RUN|PAUSE|CONT|NAME)|\s*--- PASS:|PASS$)/', $line) !== 1));
                fwrite(STDOUT, preg_replace('/^/m', '      | ', $shown)."\n");
            }
        }

        $client = $work.'/api/client.go';
        $written = (string) file_get_contents($client);
        $problems = [];

        // Control 1: a generated line indented one column too far has to be listed by the format check.
        $indented = (string) preg_replace('/^\t(?=\S)/m', "\t ", $written, 1, $count);

        if ($count !== 1 || ! $refuses($client, $indented, static fn (): bool => str_contains($run($work, $toolchain, escapeshellarg($gofmt).' -l .')[1], 'api/client.go'))) {
            $problems[] = 'gofmt passed a mis-indented generated line';
        }

        // Control 2: one JSON key on two fields of a struct in the generated package has to fail `go vet`.
        $tagged = $written."\ntype neverSent struct {\n\tA string `json:\"a\"`\n\tB string `json:\"a\"`\n}\n";

        if (! $refuses($client, $tagged, static fn (): bool => $run($work, $toolchain, 'go vet ./api/')[0] !== 0)) {
            $problems[] = 'vet passed one JSON key on two fields in api/client.go';
        }

        // Control 3: a name nothing declares in the generated package has to fail the build.
        if (! $refuses($client, $written."\nvar _ = neverDeclared\n", static fn (): bool => $run($work, $toolchain, 'go build ./...')[0] !== 0)) {
            $problems[] = 'build passed a name nothing declares in api/client.go';
        }

        // Control 4: a name nothing declares in the generated table has to fail vet. `go build` leaves a test file
        // out, so this is what shows the table is compiled, whether or not the model has a corpus to replay.
        $table = $work.'/'.TableWriter::PATH;

        if (! $refuses($table, file_get_contents($table)."\nvar _ = neverDeclared\n", static fn (): bool => $run($work, $toolchain, "go vet ./{$conformance}/")[0] !== 0)) {
            $problems[] = 'vet passed a name nothing declares in '.TableWriter::PATH;
        }

        $shown = 'a mis-indented line is listed by gofmt; a repeated JSON key fails vet; an undeclared name fails build, and vet in the table';

        if ($recorded) {
            // A replay that is red on a case, with the difference it has to name. A replay that did not compile, or
            // failed for another reason, is not the red a control is after.
            $red = static fn (string $difference): callable => static function () use ($run, $work, $toolchain, $replay, $difference): bool {
                [$status, $output] = $run($work, $toolchain, $replay);

                return $status !== 0
                    && preg_match('/^ {8}--- FAIL: TestReplay\/[^\/\s]+\/[^\/\s]+ \(/m', $output) === 1
                    && str_contains($output, "{$difference}: sent ");
            };

            // Control 5: a recorded request that is not what the client sends has to fail the replay.
            $domain = "{$work}/{$conformance}/cases/".basename($corpus[0]);
            $changed = preg_replace('/^( +"path": "[^"]+)"/m', '$1x"', (string) file_get_contents($domain), 1, $count);

            if ($count !== 1) {
                $problems[] = 'no recorded path was found to change in '.basename($domain);
            } elseif (! $refuses($domain, (string) $changed, $red('path'))) {
                $problems[] = 'the replay passed a recorded path the client does not send';
            }

            // Control 6: a query argument the generated code sends under another name has to fail the replay.
            $renamed = null;

            foreach (glob($work.'/api/*_service.go') ?: [] as $service) {
                $other = preg_replace('/^(\truntime\.Query(?:Opt|Or|List)?\(request, "[^"]+)"/m', '$1x"', (string) file_get_contents($service), 1, $count);

                if ($count === 1) {
                    $renamed = $refuses($service, (string) $other, $red('query'));

                    break;
                }
            }

            if ($renamed !== true) {
                $problems[] = $renamed === null ? 'no generated query argument was found to rename' : 'the replay passed a renamed query argument';
            }

            $shown .= '; a changed recorded path and a renamed query argument each fail the replay on a case';
        }

        if ($behaves) {
            // Control 4: a default the generated code sends under another value has to fail the behaviour tests.
            $service = $work.'/api/nodes_service.go';
            $other = str_replace('int64(25)', 'int64(26)', (string) file_get_contents($service), $count);

            if ($count !== 1) {
                $problems[] = 'no generated default was found to change in api/nodes_service.go';
            } elseif (! $refuses($service, $other, static fn (): bool => $run($work, $toolchain, 'go test -count=1 ./api/')[0] !== 0)) {
                $problems[] = 'the behaviour tests passed a default the API does not declare';
            }

            $shown .= '; a changed default fails the behaviour tests';
        }

        fwrite(STDOUT, sprintf("    %-7s %s\n", 'control', $problems === [] ? "ok ({$shown})" : 'FAILED ('.implode('; ', $problems).')'));

        if (! $recorded) {
            fwrite(STDOUT, sprintf("    %-7s %s\n", 'replay', 'none (the model has no PHP client to record; its table is formatted, vetted and compiled)'));
        }

        $failed = $failed || $problems !== [];
    }

    if ($keep) {
        fwrite(STDOUT, "  kept    {$work}\n");
    }
}

if (! $keep) {
    $remove($root);
}

fwrite(STDOUT, "\ngo client: ".($failed ? 'FAILED' : 'every model formats, builds, vets and tests on '.implode(' and ', array_keys($toolchains)).', every model with a corpus replays it'.(in_array('stress', $models, true) ? ', the stress client behaves as its tests say' : '').', and every control fails as it should')."\n");

exit($failed ? 1 : 0);
