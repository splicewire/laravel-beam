<?php

namespace Splicewire\Beam\Codegen\Polyglot\Conformance;

/**
 * One call of one method with arguments made up from the surface. The PHP client is called with it to record the
 * request it sends, and the Go and Rust clients are called with it to send the same one.
 *
 * `arguments` is keyed by argument name ({@see \Splicewire\Beam\Codegen\Polyglot\Surface\Arg::$name}) and holds JSON
 * values. An argument the method fixes is never in it. A file is `{"filename": …, "content": …}`.
 */
final readonly class WireCase
{
    /**
     * @param  array<string, mixed>  $arguments
     * @param  string|null  $file  the argument that is the multipart file, when the request has one
     */
    public function __construct(
        public string $domain,
        public string $method,
        public CaseKind $kind,
        public string $request,
        public array $arguments,
        public ?string $file = null,
    ) {}

    public function id(): string
    {
        return "{$this->domain}.{$this->method}.{$this->kind->value}";
    }

    /**
     * The case as the corpus holds it, without the recorded request.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id(),
            'request' => $this->request,
            'method' => $this->method,
            'auth' => $this->kind->auth()->value,
            'arguments' => (object) $this->arguments,
        ];
    }

    /**
     * The case as {@see WireRecorder::record()} takes it.
     *
     * @return array{id: string, domain: string, method: string, auth: string, arguments: object, file: string|null}
     */
    public function job(): array
    {
        return [
            'id' => $this->id(),
            'domain' => $this->domain,
            'method' => $this->method,
            'auth' => $this->kind->auth()->value,
            'arguments' => (object) $this->arguments,
            'file' => $this->file,
        ];
    }
}
