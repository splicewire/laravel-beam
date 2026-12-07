<?php

namespace Splicewire\Beam\Codegen\Polyglot\Surface;

/** One domain of the registry: its methods in registry order, a request's variants after its primary method. */
final readonly class Service
{
    /**
     * @param  list<Method>  $methods
     */
    public function __construct(
        public string $domain,
        public array $methods,
    ) {}

    /**
     * The service's requests, each once, in registry order.
     *
     * @return list<Request>
     */
    public function requests(): array
    {
        $requests = [];
        foreach ($this->methods as $method) {
            $requests[$method->request->key] = $method->request;
        }

        return array_values($requests);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'domain' => $this->domain,
            'requests' => array_map(fn (Request $request): array => $request->toArray(), $this->requests()),
            'methods' => array_map(fn (Method $method): array => $method->toArray(), $this->methods),
        ];
    }
}
