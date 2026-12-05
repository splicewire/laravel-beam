<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.core /config_overrides` ({@see BeamCoreSection}).
 */
class BeamCoreConfigOverridesConfig extends Data
{
    public function __construct(
        #[Title('Cache store'), Description('The cache store that holds the published-overrides token. It must be shared by every process and not tenant-scoped. Unset: the default store.'), ConfigKey(env: 'BEAM_CONFIG_OVERRIDES_CACHE_STORE')]
        public ?string $cache_store,
        #[Title('Recheck interval'), Description('How often, in seconds, a long-running process re-reads the override store if a cache write failed. 0 re-reads on every request, job or command.'), ConfigKey(env: 'BEAM_CONFIG_OVERRIDES_RECHECK_SECONDS')]
        public int $recheck_seconds,
        #[Title('Tenant ability'), Description('The gate ability that lets a user edit their workspace\'s own config overrides. Unset: no tenant user may.'), ConfigKey(env: 'BEAM_CONFIG_OVERRIDES_TENANT_ABILITY')]
        public ?string $tenant_ability,
    ) {}
}
