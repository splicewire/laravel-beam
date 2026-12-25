<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\MapValues;
use Schemastud\DataSchemas\Attributes\Title;
use Splicewire\Beam\Config\Attributes\ConfigKey;
use Splicewire\Beam\Config\Attributes\ConfigRoot;
use Splicewire\Beam\Config\ConfigSection;

/**
 * `beam.seed` as a Config Section (ADR-0245; config-sections ticket 13): which Seeding Scenario `splicewire:beam:seed`
 * runs. Every key is deploy-only and not overridable, as generated.
 */
#[ConfigRoot(root: 'beam.seed', title: 'Seeding', description: 'Which seed steps this host runs, as named scenarios.')]
class BeamSeedSection extends ConfigSection
{
    /**
     * @phpstan-param  array<string, array<string, mixed>>  $scenarios
     */
    public function __construct(
        #[Title('Default scenario'), Description('The scenario every seed run uses unless --scenario names another. Unset: the scenario for the environment, then baseline. An unknown name is an error.'), ConfigKey(env: 'BEAM_SEED_SCENARIO')]
        public ?string $scenario,
        #[Title('Host scenarios'), Description('This host\'s scenarios by name, each an include and an exclude list of step packages or memberships such as demo. A name a package already ships is replaced whole; a new name adds a scenario.'), ConfigKey, MapValues(BeamSeedScenarioConfig::class)]
        public array $scenarios,
    ) {}
}
