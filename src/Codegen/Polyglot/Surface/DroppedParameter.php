<?php

namespace Splicewire\Beam\Codegen\Polyglot\Surface;

/**
 * A query parameter the spec declares and the PHP client cannot send, so the Go and Rust clients do not send it
 * either. It is listed here, and counted in each manifest, so that leaving it out is never silent.
 */
final readonly class DroppedParameter
{
    public function __construct(
        public string $wire,
        public DroppedReason $reason,
    ) {}

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return ['wire' => $this->wire, 'reason' => $this->reason->value];
    }
}
