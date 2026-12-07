<?php

namespace Splicewire\Beam\Codegen\Polyglot\Rust;

/** A Rust type as the emitter writes it: a path and the generic arguments it takes, so a long one can be broken. */
final readonly class TypeText
{
    /**
     * @param  list<TypeText>  $arguments
     */
    public function __construct(
        public string $head,
        public array $arguments = [],
    ) {}

    public static function of(string $head, TypeText ...$arguments): self
    {
        return new self($head, array_values($arguments));
    }

    /** The type on one line. */
    public function inline(): string
    {
        if ($this->arguments === []) {
            return $this->head;
        }

        return $this->head.'<'.implode(', ', array_map(static fn (TypeText $argument): string => $argument->inline(), $this->arguments)).'>';
    }
}
