<?php

namespace Splicewire\Beam\Enums;

use Schemastud\DataSchemas\Attributes\Title;
use Schemastud\DataSchemas\Contracts\ProvidesEnumLabel;

/**
 * A record's version health, read off the envelope columns rather than the payload (frame-foundation 117):
 *
 * - `failed`: its `migration_status` is `failed`;
 * - `behind`: it was written under a schema `$id` other than its kind's head, and it has not failed;
 * - `current`: neither.
 *
 * The stored `migration_status` stays stale until a row is read or drained, so `behind` compares the written `$id`
 * with the head; it does not trust a `current` stamp. The labels are declared text with derived keys
 * (`beam::enums.Splicewire/Beam/Enums/ParticleHealth.cases.<Case>.label`), so a chip never shows the raw value.
 */
#[Title('Health')]
enum ParticleHealth: string implements ProvidesEnumLabel
{
    case Current = 'current';
    case Behind = 'behind';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Current => 'Current',
            self::Behind => 'Behind the schema',
            self::Failed => 'Migration failed',
        };
    }
}
