<?php

namespace Splicewire\Beam\Codegen\Polyglot\Conformance;

/** A method the corpus holds no case for, and why. */
final readonly class Uncased
{
    public function __construct(
        public string $domain,
        public string $method,
        public UncasedReason $reason,
        public string $detail,
    ) {}

    /**
     * @return array{method: string, reason: string, detail: string}
     */
    public function toArray(): array
    {
        return ['method' => $this->method, 'reason' => $this->reason->value, 'detail' => $this->detail];
    }
}
