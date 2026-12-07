<?php

namespace Splicewire\Beam\Codegen\Polyglot;

use InvalidArgumentException;

/**
 * Thrown when the surface cannot be described. Generation stops: the Go and Rust clients are never written from a
 * description that guessed (contract, second opening rule). `operation` is the `"VERB /path"` key the shape belongs
 * to, when it belongs to one.
 */
final class UncoveredShape extends InvalidArgumentException
{
    public function __construct(
        public readonly UncoveredReason $reason,
        public readonly ?string $operation,
        string $detail,
    ) {
        parent::__construct(($operation === null ? '' : "[{$operation}] ").$detail." ({$reason->value})");
    }
}
