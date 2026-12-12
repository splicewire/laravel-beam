<?php

namespace Splicewire\Beam\Tests\Fixtures\Config;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\MapValues;
use Schemastud\DataSchemas\Attributes\Title;
use Splicewire\Beam\Config\Attributes\ConfigKey;
use Splicewire\Beam\Config\Attributes\ConfigRoot;
use Splicewire\Beam\Config\ConfigSection;
use Splicewire\Beam\Enums\ConfigEffect;
use Splicewire\Beam\Enums\ConfigTier;

/**
 * Fixture (config-sections 10b review): {@see TenantPanelsSection} as a later package version that CLOSES `theme` to the
 * tenant tier (config-sections 17), so a tenant row stored before the close holds a pointer the tenant may no longer see.
 */
#[ConfigRoot(root: 'tpanels', title: 'Tenant panels', description: 'Panels a workspace may tune.')]
class TenantPanelsThemeClosedSection extends ConfigSection
{
    public function __construct(
        #[Title('Review required'), Description('Publishes go to review first.')]
        #[ConfigKey(ceiling: ConfigTier::Tenant, effect: ConfigEffect::Live, env: 'BEAM_FIXTURE_TPANELS_REVIEW')]
        public bool $review,
        #[Title('Theme')]
        #[ConfigKey(ceiling: ConfigTier::Tenant, effect: ConfigEffect::Live, closed: [ConfigTier::Tenant])]
        public string $theme,
        #[Title('Limit')]
        #[ConfigKey(ceiling: ConfigTier::Operator, effect: ConfigEffect::Live)]
        public int $limit,
        #[Title('Driver')]
        public string $driver,
        #[Title('Group'), ConfigKey(ceiling: ConfigTier::Tenant, effect: ConfigEffect::Live)]
        public TenantPanelsGroup $group,
        /** @var array<string, string> */
        #[Title('Routes'), ConfigKey(ceiling: ConfigTier::Tenant, effect: ConfigEffect::Live), MapValues('string')]
        public array $routes,
        /** @var array<string, string>|null */
        #[Title('Extras'), ConfigKey(ceiling: ConfigTier::Tenant, effect: ConfigEffect::Live), MapValues('string')]
        public ?array $extras,
    ) {}
}
