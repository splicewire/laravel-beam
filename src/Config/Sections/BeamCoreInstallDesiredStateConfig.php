<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\ArrayItems;
use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.core /install/desired_state` ({@see BeamCoreSection}).
 */
class BeamCoreInstallDesiredStateConfig extends Data
{
    /**
     * @phpstan-param  list<string>  $docs_paths
     */
    public function __construct(
        #[Title('Docs paths'), Description('Site paths a guest must be able to open. Empty for a host with no docs.'), ConfigKey, ArrayItems('string')]
        public array $docs_paths,
        #[Title('Sign-in probe path'), Description('A signed-in page a guest must be redirected from, not shown an error.'), ConfigKey]
        public string $frame_probe_path,
        #[Title('CI record'), Description('Where a host may record its last CI check run. A record for another commit is reported stale.'), ConfigKey]
        public string $ci_check_record,
    ) {}
}
