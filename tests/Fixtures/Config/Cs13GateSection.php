<?php

namespace Splicewire\Beam\Tests\Fixtures\Config;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Splicewire\Beam\Config\Attributes\ConfigKey;
use Splicewire\Beam\Config\Attributes\ConfigRoot;
use Splicewire\Beam\Config\ConfigSection;
use Splicewire\Beam\Enums\ConfigEffect;
use Splicewire\Beam\Enums\ConfigTier;

/**
 * Fixture (config-sections ticket 13, Contract step): a fully described section the doctor gate passes, until a test
 * plants an uncovered key under it or a provider that reads its live key during boot.
 */
#[ConfigRoot(root: 'cs13.gate', title: 'Gate fixture', description: 'The section the ticket 13 doctor-gate tests plant defects under.')]
class Cs13GateSection extends ConfigSection
{
    public function __construct(
        #[Title('Enabled'), Description('Whether the gate fixture is on; an operator may change it at runtime.')]
        #[ConfigKey(ceiling: ConfigTier::Operator, effect: ConfigEffect::Live)]
        public bool $enabled,
        #[Title('Label'), Description('A label fixed at deploy.')]
        #[ConfigKey]
        public string $label,
    ) {}
}
