<?php

/*
 * The `polyglot:go-client` command (`composer polyglot:go-client -- <module dir>`): prove that what the Go emitter
 * writes is a package the Go toolchain accepts as it stands, and that it sends and reads what it should.
 *
 * `<module dir>` is a checkout of `splicewire/go-connector`, which holds the hand-written runtime the generated code
 * calls. For each model of GoClientModels (`things`, `stress`, `flagship`) this copies the module to a temporary
 * directory, replaces `api/` and `MANIFEST.json` with the emitter's files exactly as written, and runs, on each Go
 * the client builds on,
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
 * `stress` is the model built by hand for the branches no API reaches, and compiling it says nothing about what those
 * branches send. Its behaviour tests (tests/Codegen/Polyglot/Go/behaviour/stress_test.go) are put beside the
 * generated package and call it through a recorder: `go test ./api/` has to pass one test for each test the file
 * holds, counted here from the file and there by the tests that ran.
 *
 * Controls then show the checks can fail, on each Go: one generated line is indented a column too far and `gofmt -l`
 * must list its file (so `gofmt` is not skipping the generated files); a struct with one JSON key on two fields is
 * added to `api/client.go` and `go vet` must refuse it; a name nothing declares is added and `go build` must refuse
 * it; and for `stress` one default the generated code sends is changed and the behaviour tests must fail.
 *
 * The module's root holds an example written against the services GoClientModels::COMMITTED has, and `go test`
 * compiles it, so it is left out of the copy for any other model.
 *
 * It needs `go` on the PATH and exits 2 naming the install when it is missing. It never writes to `<module dir>`;
 * what it compiles is kept in Go's own build cache. Every command runs with the module proxy off: the module depends
 * on nothing but the standard library, and a build that reached for anything else would fail here. `--model=<name>`
 * keeps one model and can be given more than once; `--keep` leaves the temporary modules in place and prints where.
 */

use Splicewire\Beam\Tests\Codegen\Polyglot\Go\GoClientModels;

require __DIR__.'/../vendor/autoload.php';

// The last release of the line the module's `go.mod` names as its minimum.
$floor = 'go1.22.12';

// The files of the module's root that name the services of the committed model.
$committedOnly = ['example_test.go'];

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

foreach ($models as $model) {
    $behaves = $model === 'stress';
    $files = GoClientModels::files($model);
    $work = sys_get_temp_dir().'/splicewire-go-proof-'.$model;

    $remove($work);
    $copy($module, $work);
    $work = (string) realpath($work);
    $remove($work.'/api');
    $remove($work.'/MANIFEST.json');

    if ($model !== GoClientModels::COMMITTED) {
        foreach ($committedOnly as $example) {
            $remove($work.'/'.$example);
        }
    }

    foreach ($files as $path => $bytes) {
        @mkdir(dirname($work.'/'.$path), 0777, true);
        file_put_contents($work.'/'.$path, $bytes);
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
            'test' => 'go test -count=1 -v ./...',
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

            if ($step === 'test') {
                $note = ' ('.preg_match_all('/^--- PASS: /m', $output).' passed'.($model === GoClientModels::COMMITTED ? ', the module\'s example of the generated client among them' : ', without the module\'s example of the committed client').')';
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

        $shown = 'a mis-indented line is listed by gofmt; a repeated JSON key fails vet; an undeclared name fails build';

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

        $failed = $failed || $problems !== [];
    }

    if ($keep) {
        fwrite(STDOUT, "  kept    {$work}\n");
    } else {
        $remove($work);
    }
}

fwrite(STDOUT, "\ngo client: ".($failed ? 'FAILED' : 'every model formats, builds, vets and tests on '.implode(' and ', array_keys($toolchains)).(in_array('stress', $models, true) ? ', the stress client behaves as its tests say' : '').', and every control fails as it should')."\n");

exit($failed ? 1 : 0);
