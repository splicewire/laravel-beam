<?php

namespace Splicewire\Beam\Codegen\Polyglot\Go;

/**
 * The names of the `api` package. Go has one package for every service, record, enum, constant, input and builder,
 * so each is claimed here before it is written and a second claim of one name stops generation.
 *
 * The order of the claims is fixed (records, enums and their constants, then each service with its builders and
 * inputs), so the same surface always names the same pair.
 */
final class Scope
{
    /** The names the generated client has for itself in every client. */
    private const array KEPT = [
        'Client' => 'the generated client',
        'NewClient' => 'the constructor of the generated client',
    ];

    /** @var array<string, string> identifier => what it is */
    private array $taken = [];

    /**
     * @param  string  $what  what the identifier is, for the message of a later claim: `the type [Thing]`
     * @param  string  $as  how the message begins: `It would be the Go struct`
     */
    public function claim(string $identifier, string $what, ?string $where, string $as): void
    {
        if (isset(self::KEPT[$identifier])) {
            throw new Unemittable(UnemittableReason::ReservedName, $where, "{$as} [{$identifier}], which is ".self::KEPT[$identifier].'.');
        }

        if (isset($this->taken[$identifier])) {
            throw new Unemittable(UnemittableReason::NameTwice, $where, "{$as} [{$identifier}], which {$this->taken[$identifier]} already is.");
        }

        $this->taken[$identifier] = $what;
    }
}
