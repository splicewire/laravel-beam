<?php

namespace Splicewire\Beam\Codegen\Polyglot\Conformance;

use ArrayObject;
use Closure;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionObject;
use ReflectionParameter;
use RuntimeException;
use Throwable;

/**
 * Calls the PHP client with a corpus case and returns the request it sent, as the corpus holds it (contract section
 * 9). The PHP client is the oracle: what it sends is what Go and Rust must send.
 *
 * This file names no class but its own and PHP's, so a process that has the PHP client and not this package can load
 * it by path. The caller builds the client: `connect` is given the case's `auth` and a function to hand each request
 * the client sends, as its method, its path as sent, its query string as sent, its headers by lower-case name and its
 * body. It answers each request `200` with `{}` and returns the client.
 *
 * How a case becomes a call:
 *
 * - The service is the client's one public method that takes nothing and returns `…\Resource\<Domain>`.
 * - Each parameter of the method takes the case argument of its name. The file argument's content goes to the
 *   parameter of its name and its file name to `fileName`.
 * - A required `array` parameter the case names nothing for is a payload: it takes, by name, the arguments no
 *   parameter is named for. With arguments left over and not exactly one such parameter the case fails, naming them.
 * - Any other required parameter the case names nothing for takes `null` when its type allows it, and fails the case
 *   by name when it does not. The PHP generator declares an optional parameter ahead of a required one, PHP then
 *   treats it as required, and `null` is what a PHP caller has to write there.
 * - A method that throws after sending its request has still sent it. One that sends no request, or more than one,
 *   fails the case.
 */
final class WireRecorder
{
    /** The headers a recorded request keeps, in the order they are written. */
    private const HEADERS = ['accept', 'authorization', 'content-type', 'x-guest-token'];

    /**
     * @param  Closure(string, Closure(string, string, string, array<string, string>, string): void): object  $connect
     */
    public function __construct(private readonly Closure $connect) {}

    /**
     * @param  array{id: string, domain: string, method: string, auth: string, arguments: array<string, mixed>, file: string|null}  $case
     * @return array<string, mixed>
     */
    public function record(array $case): array
    {
        /** @var ArrayObject<int, array<string, mixed>> $seen */
        $seen = new ArrayObject;

        $client = ($this->connect)(
            $case['auth'],
            function (string $method, string $path, string $query, array $headers, string $body) use ($seen): void {
                $seen->append(self::reduce($method, $path, $query, $headers, $body));
            },
        );

        $service = $this->service($client, $case['domain']);

        if (! method_exists($service, $case['method'])) {
            throw new RuntimeException("The PHP client's {$case['domain']} has no method {$case['method']}.");
        }

        $method = new ReflectionMethod($service, $case['method']);
        $arguments = $this->arguments($method, $case['arguments'], $case['file']);

        try {
            $method->invokeArgs($service, $arguments);
        } catch (Throwable $thrown) {
            if (count($seen) === 0) {
                throw new RuntimeException('The PHP client sent nothing: '.$thrown::class.': '.$thrown->getMessage(), 0, $thrown);
            }
        }

        if (count($seen) !== 1) {
            throw new RuntimeException('The PHP client sent '.count($seen).' requests where one call sends one.');
        }

        return $seen[0];
    }

    /**
     * A request as the corpus holds it: the method, the path as sent, the query as decoded pairs in the order sent,
     * the four headers the contract compares, and the body as a value.
     *
     * @param  array<string, string>  $headers  by lower-case name
     * @return array<string, mixed>
     */
    public static function reduce(string $method, string $path, string $query, array $headers, string $body): array
    {
        $kept = [];

        foreach (self::HEADERS as $name) {
            if (array_key_exists($name, $headers)) {
                $kept[$name] = $name === 'content-type' ? self::mediaType($headers[$name]) : $headers[$name];
            }
        }

        $pairs = [];

        foreach ($query === '' ? [] : explode('&', $query) as $pair) {
            [$name, $value] = explode('=', $pair, 2) + [1 => ''];
            $pairs[] = [urldecode($name), urldecode($value)];
        }

        return [
            'method' => strtoupper($method),
            'path' => $path,
            'query' => $pairs,
            'headers' => (object) $kept,
            'body' => self::body($headers['content-type'] ?? '', $body),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function body(string $contentType, string $body): array
    {
        if (self::mediaType($contentType) === 'multipart/form-data') {
            return ['kind' => 'multipart', 'parts' => self::parts($contentType, $body)];
        }

        if ($body === '') {
            return ['kind' => 'none'];
        }

        return ['kind' => 'json', 'json' => json_decode($body, false, 512, JSON_THROW_ON_ERROR)];
    }

    /**
     * The parts of a multipart body, in order.
     *
     * @return list<array<string, string>>
     */
    private static function parts(string $contentType, string $body): array
    {
        if (preg_match('/boundary="?([^";]+)"?/i', $contentType, $found) !== 1) {
            throw new RuntimeException("The multipart Content-Type [{$contentType}] names no boundary.");
        }

        $parts = [];

        foreach (array_slice(explode("--{$found[1]}", $body), 1) as $chunk) {
            if (str_starts_with($chunk, '--')) {
                break;
            }

            [$head, $content] = explode("\r\n\r\n", $chunk, 2) + [1 => null];

            if ($content === null || preg_match('/\bname="([^"]*)"/', $head, $name) !== 1) {
                throw new RuntimeException('A multipart part has no name.');
            }

            $part = ['name' => $name[1]];

            if (preg_match('/\bfilename="([^"]*)"/', $head, $file) === 1) {
                $part['filename'] = $file[1];
            }

            $parts[] = $part + ['content' => str_ends_with($content, "\r\n") ? substr($content, 0, -2) : $content];
        }

        return $parts;
    }

    private static function mediaType(string $contentType): string
    {
        return strtolower(trim(explode(';', $contentType)[0]));
    }

    private function service(object $client, string $domain): object
    {
        $found = [];

        foreach ((new ReflectionObject($client))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $type = $method->getReturnType();

            if ($method->isStatic() || $method->getNumberOfParameters() !== 0 || ! $type instanceof ReflectionNamedType) {
                continue;
            }

            if (str_ends_with($type->getName(), "\\Resource\\{$domain}")) {
                $found[] = $method;
            }
        }

        if (count($found) !== 1) {
            throw new RuntimeException('The PHP client has '.count($found)." methods returning the {$domain} service where it has one.");
        }

        $service = $found[0]->invoke($client);

        if (! is_object($service)) {
            throw new RuntimeException("The PHP client's {$found[0]->getName()}() returned no service.");
        }

        return $service;
    }

    /**
     * The call's arguments by parameter name.
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function arguments(ReflectionMethod $method, array $given, ?string $file): array
    {
        $arguments = [];
        $spare = [];

        if ($file !== null && array_key_exists($file, $given)) {
            $upload = $given[$file];

            if (! is_array($upload) || ! is_string($upload['filename'] ?? null) || ! is_string($upload['content'] ?? null)) {
                throw new RuntimeException("The file argument {$file} is not a file name and its content.");
            }

            $given[$file] = $upload['content'];
            $given['fileName'] = $upload['filename'];
        }

        foreach ($method->getParameters() as $parameter) {
            if (array_key_exists($parameter->getName(), $given)) {
                $arguments[$parameter->getName()] = $given[$parameter->getName()];
                unset($given[$parameter->getName()]);
            } elseif (! $parameter->isOptional()) {
                $spare[$parameter->getName()] = $parameter;
            }
        }

        $payloads = array_keys(array_filter($spare, fn (ReflectionParameter $parameter): bool => self::isPayload($parameter)));

        if (count($payloads) === 1) {
            $arguments[$payloads[0]] = $given;
            $given = [];
            unset($spare[$payloads[0]]);
        }

        if ($given !== []) {
            throw new RuntimeException('The method '.$method->getName().'() has no parameter for the argument(s) '.implode(', ', array_keys($given)).'.');
        }

        foreach ($spare as $name => $parameter) {
            if ($parameter->getType() === null || ! $parameter->getType()->allowsNull()) {
                throw new RuntimeException("The case gives nothing for the required parameter {$name} of {$method->getName()}().");
            }

            $arguments[$name] = null;
        }

        return $arguments;
    }

    /** A parameter declared `array`, not `?array`. */
    private static function isPayload(ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();

        return $type instanceof ReflectionNamedType && $type->getName() === 'array' && ! $type->allowsNull();
    }
}
