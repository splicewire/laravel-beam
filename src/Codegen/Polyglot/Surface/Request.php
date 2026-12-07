<?php

namespace Splicewire\Beam\Codegen\Polyglot\Surface;

/**
 * One registered operation as a request: what is sent, and from which arguments.
 *
 * `name` is the PHP request class name. `queryArgs` holds the plain query arguments in spec order and then one
 * argument per bracketed family. `dropped` lists the query parameters no client sends.
 */
final readonly class Request
{
    /**
     * @param  list<Arg>  $pathArgs
     * @param  list<Arg>  $queryArgs
     * @param  list<DroppedParameter>  $dropped
     */
    public function __construct(
        public string $key,
        public string $verb,
        public string $path,
        public string $name,
        public array $pathArgs,
        public array $queryArgs,
        public Body $body,
        public array $dropped = [],
    ) {}

    /**
     * Every argument in the order of the PHP request constructor: path, body, query.
     *
     * @return list<Arg>
     */
    public function args(): array
    {
        return [...$this->pathArgs, ...$this->body->args, ...$this->queryArgs];
    }

    public function arg(string $name): ?Arg
    {
        foreach ($this->args() as $arg) {
            if ($arg->name === $name) {
                return $arg;
            }
        }

        return null;
    }

    /** Whether the request has an input value: it does when anything but path arguments can be passed. */
    public function hasInput(): bool
    {
        return $this->body->args !== [] || $this->queryArgs !== [];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'verb' => $this->verb,
            'path' => $this->path,
            'name' => $this->name,
            'pathArgs' => array_map(fn (Arg $arg): array => $arg->toArray(), $this->pathArgs),
            'queryArgs' => array_map(fn (Arg $arg): array => $arg->toArray(), $this->queryArgs),
            'body' => $this->body->toArray(),
            'dropped' => array_map(fn (DroppedParameter $dropped): array => $dropped->toArray(), $this->dropped),
        ];
    }
}
