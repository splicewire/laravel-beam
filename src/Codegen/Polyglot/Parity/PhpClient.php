<?php

namespace Splicewire\Beam\Codegen\Polyglot\Parity;

/**
 * What {@see PhpClientReader} read out of a generated PHP client: its request classes and its resource methods, as
 * the PHP generator wrote them. {@see SurfaceParity} compares it with a surface.
 *
 * A request is known by `Domain/Class`, the last two segments of its class name.
 *
 * @phpstan-type PhpParam array{name: string, type: string, hasDefault: bool, default: mixed}
 * @phpstan-type PhpMember array{wire: string, accessor: string, part: string, bool: bool}
 * @phpstan-type PhpRequest array{verb: string, path: string, params: list<PhpParam>, body: string, members: list<PhpMember>, collapsed: ?string, query: array<string, string>, families: array<string, string>}
 * @phpstan-type PhpArgument array{kind: string, name: ?string, wire: ?string, value: mixed, optional: bool}
 * @phpstan-type PhpProjection array{type: string, path: ?string, required: list<string>}
 * @phpstan-type PhpMethod array{raw: string, typed: ?string, request: string, params: list<PhpParam>, typedParams: ?list<PhpParam>, arguments: list<PhpArgument>, returns: string, projection: ?PhpProjection, refusals: array<int|string, list<string>>}
 */
final readonly class PhpClient
{
    /**
     * @param  array<string, PhpRequest>  $requests  `Domain/Class` to the request class. `path` holds `{accessor}` where the endpoint interpolates a property; `body` is `none`, `json`, `collapsed` or `multipart`; a member's `part` is `value` in a JSON body and `file`, `list` or `scalar` in a multipart one
     * @param  array<string, string>  $aliases  `Domain/Class` of a class that only extends a request, to that request
     * @param  array<string, list<PhpMethod>>  $methods  domain to its sending methods, in the order of the resource class. `params` are the raw method's own parameters and `typedParams` the typed method's, which it passes on to the raw method each once and in order; `arguments` are what the raw method passes the constructor, one for each of its parameters. An argument's `kind` is `variable` (a parameter of the method, by `name`), `constant` (`value`) or `payload` (the member `wire` of the array parameter `name` a `body` hint asks for; `optional` when it may be left out, and `value` is then what is sent in its place); `returns` is `none` (no typed method), `one`, `list` or `projection`
     */
    public function __construct(
        public array $requests,
        public array $aliases,
        public array $methods,
    ) {}

    /**
     * @return list<string> every domain the client has a resource or a request class of its own for
     */
    public function domains(): array
    {
        $domains = array_keys($this->methods);
        foreach (array_keys($this->requests) as $identity) {
            $domains[] = explode('/', $identity)[0];
        }

        return array_values(array_unique($domains));
    }

    /**
     * @return array<string, PhpRequest> class name to request, for one domain
     */
    public function requestsOf(string $domain): array
    {
        $requests = [];
        foreach ($this->requests as $identity => $request) {
            [$owner, $class] = explode('/', $identity);
            if ($owner === $domain) {
                $requests[$class] = $request;
            }
        }

        return $requests;
    }

    /**
     * @return list<PhpMethod> the methods of one domain that send one request, in order
     */
    public function methodsSending(string $domain, string $class): array
    {
        return array_values(array_filter(
            $this->methods[$domain] ?? [],
            fn (array $method): bool => $method['request'] === "{$domain}/{$class}",
        ));
    }
}
