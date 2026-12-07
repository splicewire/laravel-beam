<?php

/*
 * The recording half of `polyglot:wire-corpus`. tests/record-wire-corpus.php runs it in a process of its own, because
 * the PHP client needs packages this one does not install: Saloon, and the hand-written connector of
 * `splicewire/laravel-connector` that the generated client runs under.
 *
 * It is given one argument, the path of a job file:
 *
 *     autoload   a Composer autoloader that has Saloon, Guzzle, illuminate/cache and splicewire/laravel-connector
 *     client     a directory holding the generated PHP client to record, by path under `Splicewire\Client`
 *     support    a directory holding the classes the client's host would supply, by class name
 *     recorder   the path of WireRecorder.php
 *     baseUrl, token, guestToken
 *     cases      the cases, each as WireCase::job() writes it
 *     out        where to write `{<case id>: {"expect": …} | {"error": …}}`
 *
 * The generated client in `client` is loaded ahead of the installed one, so what is recorded is the client the corpus
 * is about, under the connector that is installed. It exits 2, naming what is missing, when the autoloader lacks a
 * class it needs. A case that fails is an `error` in the output; the caller decides what that means.
 *
 * Deprecations are not reported. The generated client declares optional parameters ahead of required ones, and PHP
 * says so once for each as it loads the file; the recorder passes `null` there, as a caller must.
 */

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Psr\Http\Message\RequestInterface;
use Splicewire\Beam\Codegen\Polyglot\Conformance\WireRecorder;
use Splicewire\Client\SplicewireConnector;

$job = json_decode((string) file_get_contents($argv[1] ?? ''), true, 512, JSON_THROW_ON_ERROR);

if (! is_file($job['autoload'])) {
    fwrite(STDERR, "wire corpus: there is no autoloader at {$job['autoload']}.\n");
    exit(2);
}

error_reporting(E_ALL & ~E_DEPRECATED);

require $job['autoload'];
require $job['recorder'];

spl_autoload_register(function (string $class) use ($job): void {
    $prefix = 'Splicewire\\Client\\';

    $file = str_starts_with($class, $prefix)
        ? $job['client'].'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php'
        : $job['support'].'/'.str_replace('\\', '/', $class).'.php';

    if (is_file($file)) {
        require $file;
    }
}, true, true);

$needs = [
    'Saloon\\Http\\Connector' => 'saloonphp/saloon',
    Create::class => 'guzzlehttp/promises',
    Response::class => 'guzzlehttp/psr7',
    Repository::class => 'illuminate/cache',
    ArrayStore::class => 'illuminate/cache',
    SplicewireConnector::class => 'splicewire/laravel-connector',
];

$missing = array_filter($needs, static fn (string $class): bool => ! class_exists($class), ARRAY_FILTER_USE_KEY);

if ($missing !== []) {
    foreach ($missing as $class => $package) {
        fwrite(STDERR, "wire corpus: the autoloader {$job['autoload']} has no {$class} ({$package}).\n");
    }

    exit(2);
}

$recorder = new WireRecorder(function (string $auth, Closure $record) use ($job): object {
    $cache = new Repository(new ArrayStore);

    $connector = match ($auth) {
        'bearer' => new SplicewireConnector($job['baseUrl'], $job['token'], $cache),
        'guest' => SplicewireConnector::guest($job['baseUrl'], $job['guestToken'], $cache),
        'none' => new SplicewireConnector($job['baseUrl'], null, $cache),
    };

    $connector->sender()->getHandlerStack()->setHandler(function (RequestInterface $request) use ($record) {
        $headers = [];

        foreach (array_keys($request->getHeaders()) as $name) {
            $headers[strtolower((string) $name)] = $request->getHeaderLine((string) $name);
        }

        $record($request->getMethod(), $request->getUri()->getPath(), $request->getUri()->getQuery(), $headers, (string) $request->getBody());

        return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], '{}'));
    });

    return $connector;
});

$results = [];

foreach ($job['cases'] as $case) {
    try {
        $results[$case['id']] = ['expect' => $recorder->record($case)];
    } catch (Throwable $thrown) {
        $results[$case['id']] = ['error' => $thrown->getMessage()];
    }
}

file_put_contents($job['out'], json_encode((object) $results, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
exit(0);
