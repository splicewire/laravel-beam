<?php

namespace Splicewire\Beam\Codegen\Polyglot\Surface;

/**
 * One member of a JSON body or one part of a multipart body, in the order PHP sends them. `arg` is the name of the
 * argument that supplies the value. `echo` is true when that argument is a path argument: the body sends the path
 * argument's value again under `wire`, and the request has no body argument for it.
 */
final readonly class BodyMember
{
    public function __construct(
        public string $wire,
        public string $arg,
        public bool $echo = false,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['wire' => $this->wire, 'arg' => $this->arg] + ($this->echo ? ['echo' => true] : []);
    }
}
