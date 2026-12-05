<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.client /surgeon/sdk_hook_migration/bridge` ({@see BeamClientSection}).
 */
class BeamClientSurgeonSdkHookMigrationBridgeConfig extends Data
{
    public function __construct(
        #[Title('Scanner script'), Description('The path to the scanner script in the installed beam-ux package. When it is missing, the audit reports nothing.'), ConfigKey(env: 'BEAM_CLIENT_SDK_HOOK_MIGRATION_SCRIPT')]
        public string $script,
        #[Title('Node binary'), Description('The Node interpreter that runs the scanner.'), ConfigKey(env: 'BEAM_CLIENT_SDK_HOOK_MIGRATION_NODE')]
        public string $node,
        #[Title('Scanner timeout'), Description('Seconds one scanner run may take.'), ConfigKey(env: 'BEAM_CLIENT_SDK_HOOK_MIGRATION_TIMEOUT')]
        public int $timeout,
    ) {}
}
