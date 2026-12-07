<?php

namespace Splicewire\Beam\Codegen\Polyglot\Surface;

/**
 * A request's body. `args` are the arguments the body adds to the request. `members` is what goes on the wire, in
 * order, each naming the argument that supplies it; a collapsed body has no members because its one argument is the
 * whole body. `fileArg` names the multipart file argument, which is sent with a file name.
 */
final readonly class Body
{
    /**
     * @param  list<Arg>  $args
     * @param  list<BodyMember>  $members
     */
    public function __construct(
        public BodyKind $kind,
        public array $args = [],
        public array $members = [],
        public ?string $fileArg = null,
    ) {}

    /**
     * The members that send a path argument's value again.
     *
     * @return list<BodyMember>
     */
    public function echoes(): array
    {
        return array_values(array_filter($this->members, fn (BodyMember $member): bool => $member->echo));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind->value,
            'args' => array_map(fn (Arg $arg): array => $arg->toArray(), $this->args),
            'members' => array_map(fn (BodyMember $member): array => $member->toArray(), $this->members),
        ] + ($this->fileArg === null ? [] : ['fileArg' => $this->fileArg]);
    }
}
