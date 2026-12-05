<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\ArrayItems;
use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.client /surgeon/sdk_hook_migration` ({@see BeamClientSection}).
 */
class BeamClientSurgeonSdkHookMigrationConfig extends Data
{
    /**
     * @param  list<string>  $exclude_dirs
     */
    public function __construct(
        #[Title('Node bridge'), Description('How the audit runs its Node scanner.'), ConfigKey]
        public BeamClientSurgeonSdkHookMigrationBridgeConfig $bridge,
        #[Title('Excluded directories'), Description('Feature directory names the audit skips entirely.'), ConfigKey, ArrayItems('string')]
        public array $exclude_dirs,
    ) {}
}
