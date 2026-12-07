<?php

namespace Splicewire\Beam\Codegen\Polyglot\Rust;

use RuntimeException;

/** A piece of Rust that {@see Layout} has no measured rule for, so it does not guess where `rustfmt` would break it. */
final class Unlayoutable extends RuntimeException
{
    public static function line(string $line): self
    {
        return new self(sprintf('a line of %d columns has no measured break: %s', strlen($line), trim($line)));
    }
}
