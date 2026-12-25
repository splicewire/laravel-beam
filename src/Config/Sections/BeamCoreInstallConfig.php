<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\ArrayItems;
use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.core /install` ({@see BeamCoreSection}).
 */
class BeamCoreInstallConfig extends Data
{
    /**
     * @phpstan-param  list<string>  $publish_config
     */
    public function __construct(
        #[Title('Published configs'), Description('The publish tags whose config file install copies into this host, or * for all. Default: none, so the package files stay in effect.'), ConfigKey, ArrayItems('string')]
        public array $publish_config,
        #[Title('Install check'), Description('Where the install check probes this host.'), ConfigKey]
        public BeamCoreInstallDesiredStateConfig $desired_state,
    ) {}
}
