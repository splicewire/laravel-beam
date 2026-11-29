<?php

namespace Splicewire\Beam\Data\Config;

use Schemastud\DataSchemas\Attributes\Title;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;
use Splicewire\Beam\Data\BeamData;
use Splicewire\Beam\Enums\ConfigTier;

/**
 * One tier's value for one key, bottom-up, as the Config area's cascade shows it (ADR-0245). `shadowed` is a
 * package value the host's top-level copy hides; `removed` is a key a service provider took out of `config()`.
 * A secret key's layers carry no values.
 */
#[TypeScript, Title('Config layer')]
class ConfigLayerData extends BeamData
{
    public function __construct(
        public ConfigTier $tier,
        public mixed $value,
        public ?string $source,
        public bool $shadowed,
        public bool $removed,
    ) {}
}
