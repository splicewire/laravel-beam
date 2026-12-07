<?php

namespace Splicewire\Beam\Codegen\Polyglot\Parity;

use RuntimeException;

/**
 * {@see PhpClientReader} met PHP it does not know how to read. The PHP generator writes a small, fixed set of
 * shapes; a new one means the generator changed, and the comparison must be taught the shape before it can pass.
 */
final class UnreadablePhpClient extends RuntimeException
{
    /**
     * @param  string  $source  the generated file, by its path in the client (an exception's own `$file` is where it was thrown)
     */
    public function __construct(public readonly string $source, string $detail)
    {
        parent::__construct("[{$source}] {$detail}");
    }
}
