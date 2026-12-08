<?php

declare(strict_types=1);

namespace Splicewire\Beam\Codegen\Polyglot\Conformance;

use RuntimeException;
use Splicewire\Beam\Codegen\Polyglot\Surface\Surface;

/**
 * Records the wire corpus of one surface with one generated PHP client (the Go and Rust client contract, section 9).
 *
 * It writes the surface's cases, calls the PHP client in `$client` with each of them in a second process, and
 * returns the corpus files that result, by file name. Nothing is sent anywhere and nothing is written but the job
 * the second process reads: the caller decides what to do with the files. `polyglot:wire-corpus` records beam's own
 * fixture models with the same second process; a host records its own client with this.
 *
 * The second process runs under `$autoload`, a Composer autoloader that has Saloon, Guzzle, illuminate/cache and
 * `splicewire/laravel-connector`, with the client in `$client` loaded ahead of the installed one.
 */
final class CorpusRecording
{
    /** The script the second process runs. */
    public const CHILD = __DIR__.'/../../../../resources/polyglot-record-wire-corpus-child.php';

    /**
     * @param  string  $client  a directory holding the generated PHP client, by path under `Splicewire\Client`
     * @param  string|null  $support  a directory holding classes the client's host would supply, by class name
     * @return array<string, string> the corpus, `<Domain>.json` => its text
     *
     * @throws RuntimeException naming every case the PHP client could not be called with, or why nothing was recorded
     */
    public static function record(Surface $surface, string $client, string $autoload, ?string $support = null): array
    {
        if (! is_file($autoload)) {
            throw new RuntimeException("wire corpus: there is no autoloader at {$autoload}.");
        }
        if (! is_dir($client)) {
            throw new RuntimeException("wire corpus: there is no generated PHP client at {$client}.");
        }

        $sets = (new CaseSynthesiser($surface))->sets();
        $cases = array_merge([], ...array_map(static fn (CaseSet $set): array => $set->cases, $sets));

        $work = sys_get_temp_dir().'/splicewire-wire-corpus-'.getmypid().'-'.bin2hex(random_bytes(4));
        $job = "{$work}/job.json";
        $out = "{$work}/out.json";
        $none = "{$work}/support";

        if (! mkdir($none, 0777, true) && ! is_dir($none)) {
            throw new RuntimeException("wire corpus: cannot create {$work}.");
        }

        try {
            file_put_contents($job, json_encode([
                'autoload' => (string) realpath($autoload),
                'client' => (string) realpath($client),
                'support' => $support ?? $none,
                'recorder' => (string) realpath(__DIR__.'/WireRecorder.php'),
                'baseUrl' => Corpus::BASE_URL,
                'token' => Corpus::TOKEN,
                'guestToken' => Corpus::GUEST_TOKEN,
                'cases' => array_map(static fn (WireCase $case): array => $case->job(), $cases),
                'out' => $out,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));

            $process = proc_open([PHP_BINARY, (string) realpath(self::CHILD), $job], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

            if (! is_resource($process)) {
                throw new RuntimeException('wire corpus: the recording process could not be started.');
            }

            stream_get_contents($pipes[1]);
            $said = trim((string) stream_get_contents($pipes[2]));
            $status = proc_close($process);

            if ($status !== 0 || ! is_file($out)) {
                throw new RuntimeException("wire corpus: the recording process stopped with status {$status} and wrote no result.".($said === '' ? '' : "\n{$said}"));
            }

            $results = get_object_vars(json_decode((string) file_get_contents($out), false, 512, JSON_THROW_ON_ERROR));
        } finally {
            foreach ([$job, $out] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            @rmdir($none);
            @rmdir($work);
        }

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
            throw new RuntimeException(sprintf("wire corpus: %d of %d cases could not be recorded:\n  %s", count($errors), count($cases), implode("\n  ", $errors)));
        }

        $files = [];

        foreach ($sets as $set) {
            $files[Corpus::file($set->domain)] = Corpus::encode($set, $expects);
        }

        ksort($files);

        return $files;
    }
}
