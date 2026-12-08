<?php

namespace Splicewire\Beam\Tests\Fixtures\Config;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Splicewire\Beam\Config\Attributes\ConfigRoot;
use Splicewire\Beam\Config\ConfigSection;

/**
 * A root that shares `nest`'s string prefix and NOT its first segment (`beam.market` and `beam.market_packages`): it is
 * not below `nest`, so the nested-root rule must leave it alone (config-sections 13).
 */
#[ConfigRoot(root: 'nest_packages', title: 'Nest packages', description: 'A sibling root on the same string prefix.')]
class NestNeighbourSection extends ConfigSection
{
    public function __construct(
        #[Title('Count'), Description('How many.')]
        public int $count,
    ) {}
}
