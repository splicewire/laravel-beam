<?php

namespace Splicewire\Beam\Codegen\Polyglot\Rust;

/**
 * The Rust names one request takes in its service's module: its builder, its input, and each of its arguments.
 */
final readonly class RequestNames
{
    /**
     * @param  string|null  $input  the input struct, when the request has one
     * @param  array<string, string>  $positional  path argument name => parameter, in path order
     * @param  array<string, string>  $fields  body or query argument name => field of the input, in argument order
     */
    public function __construct(
        public string $builder,
        public ?string $input,
        public array $positional,
        public array $fields,
    ) {}
}
