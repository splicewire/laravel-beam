<?php

namespace Splicewire\Beam\Codegen\Polyglot\Conformance;

use RuntimeException;

/** Raised inside {@see CaseSynthesiser} when a value cannot be made up. It becomes an {@see Uncased} entry. */
final class Unsynthesisable extends RuntimeException
{
    public function __construct(
        public readonly UncasedReason $reason,
        string $detail,
    ) {
        parent::__construct($detail);
    }
}
