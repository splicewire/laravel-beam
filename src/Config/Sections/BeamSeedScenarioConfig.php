<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\ArrayItems;
use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * One `beam.seed /scenarios` entry ({@see BeamSeedSection}), read by {@see \Splicewire\Beam\Seed\SeedingScenario}.
 * Either list may be left out (Optional, so the schema does not require it), which reads as empty.
 */
class BeamSeedScenarioConfig extends Data
{
    /**
     * @phpstan-param  list<string>|Optional|null  $include
     * @phpstan-param  list<string>|Optional|null  $exclude
     */
    public function __construct(
        #[Title('Include'), Description('Step packages or memberships, such as demo, this scenario runs on top of the baseline steps.'), ConfigKey, ArrayItems('string')]
        public array|Optional|null $include,
        #[Title('Exclude'), Description('Step packages or memberships this scenario leaves out. A baseline step is left out only by its package; the baseline membership itself cannot be excluded.'), ConfigKey, ArrayItems('string')]
        public array|Optional|null $exclude,
    ) {}
}
