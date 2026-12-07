<?php

namespace Splicewire\Beam\Codegen\Polyglot\Go;

use InvalidArgumentException;

/**
 * The surface holds something the Go emitter does not write. Generation stops here: nothing is written in part, and
 * the shape is never left out to let the rest through.
 */
final class Unemittable extends InvalidArgumentException
{
    /**
     * @param  string|null  $where  what was being written: an operation key, a type's name or an option
     */
    public function __construct(
        public readonly UnemittableReason $reason,
        public readonly ?string $where,
        string $detail,
    ) {
        parent::__construct(($where === null ? '' : "[{$where}] ").$detail." ({$reason->value})");
    }
}
