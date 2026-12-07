<?php

namespace Splicewire\Beam\Codegen\Polyglot\Surface;

/**
 * A refusal an operation declares: a response with this status whose body is a JSON object holding every `required`
 * member decodes to the emitted type `type` (contract section 6).
 */
final readonly class Refusal
{
    /**
     * @param  list<string>  $required
     */
    public function __construct(
        public string $status,
        public string $type,
        public array $required,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['status' => $this->status, 'type' => $this->type, 'required' => $this->required];
    }
}
