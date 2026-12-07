<?php

namespace Splicewire\Beam\Codegen\Polyglot\Rust;

use Closure;
use InvalidArgumentException;

/**
 * The surface holds something the Rust emitter does not write. Generation stops here: nothing is written in part, and
 * the shape is never left out to let the rest through.
 */
final class Unemittable extends InvalidArgumentException
{
    /**
     * @param  string|null  $where  what was being written: an operation key, a type's name or a file
     */
    public function __construct(
        public readonly UnemittableReason $reason,
        public readonly ?string $where,
        string $detail,
    ) {
        parent::__construct(($where === null ? '' : "[{$where}] ").$detail." ({$reason->value})");
    }

    /**
     * Runs a writer and names what it was writing when a line has no measured layout.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    public static function unlessUnlayoutable(string $where, Closure $write): mixed
    {
        try {
            return $write();
        } catch (Unlayoutable $unlayoutable) {
            throw new self(UnemittableReason::Layout, $where, ucfirst($unlayoutable->getMessage()).'.');
        }
    }
}
