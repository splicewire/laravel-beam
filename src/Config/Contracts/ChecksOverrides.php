<?php

namespace Splicewire\Beam\Config\Contracts;

use Splicewire\Beam\Config\ConfigSectionRefusal;
use Splicewire\Beam\Enums\ConfigTier;

/**
 * A Config Section whose keys constrain one another (config-sections 34): a rule its JSON Schema cannot say, such as
 * "this switch needs that list non-empty". The section class implements it; the override store calls it on the write
 * that would produce a new candidate document for the writing tier:
 *
 * - a draft save, right after the section schema gate accepts, inside the save's transaction;
 * - a publish, and a pin move to the HEAD version (a Release's forward publish), before the pin moves.
 *
 * It is NOT called on a pin move to an older version or to null (a rollback: recovery is never refusable), on a restore
 * (a restore is a draft; the publish that follows is checked), or on a discard or a lock. It judges the state the write
 * produces, not the write, so the same rule also refuses the reverse write.
 *
 * A section that does not implement it is never asked, and its writes and refusals are unchanged.
 */
interface ChecksOverrides
{
    /**
     * @param  array<array-key, mixed>  $candidate  the governed section document the write would produce: every tier
     *                                              below the writer's, with the writer's draft applied
     * @param  ConfigTier  $tier  the tier being written
     * @return list<ConfigSectionRefusal> empty to admit
     */
    public static function checkOverride(array $candidate, ConfigTier $tier): array;
}
