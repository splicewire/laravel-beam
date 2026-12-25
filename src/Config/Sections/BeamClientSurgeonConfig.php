<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\ArrayItems;
use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\MapValues;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.client /surgeon` ({@see BeamClientSection}).
 */
class BeamClientSurgeonConfig extends Data
{
    /**
     * @param  list<string>  $sdk_package_mounts
     *
     * @phpstan-param  array<string, string>  $spec_exclusions
     */
    public function __construct(
        #[Title('Hook migration audit'), Description('The audit that finds hand-written query wrappers a generated hook already covers.'), ConfigKey]
        public BeamClientSurgeonSdkHookMigrationConfig $sdk_hook_migration,
        #[Title('SDK package mounts'), Description('Package path segments whose next segment names the endpoint family in the SDK.'), ConfigKey, ArrayItems('string')]
        public array $sdk_package_mounts,
        #[Title('SDK source host'), Description('True only at the host the SDK is generated from: the endpoint-drift audit compares the SDK\'s literals with this host\'s routes only then.'), ConfigKey(env: 'BEAM_CLIENT_SDK_SOURCE_HOST')]
        public bool $sdk_source_host,
        #[Title('SDK package'), Description('The composer package of the generated PHP SDK the SDK audits scan.'), ConfigKey(env: 'BEAM_CLIENT_SDK_PACKAGE')]
        public string $sdk_package,
        #[Title('SDK namespace'), Description('The PHP namespace of that SDK\'s request classes.'), ConfigKey(env: 'BEAM_CLIENT_SDK_NAMESPACE')]
        public string $sdk_namespace,
        #[Title('Spec exclusions'), Description('Live routes this host deliberately leaves out of its OpenAPI spec, as a route pattern mapped to the reason. A listed route is not reported as naming drift.'), ConfigKey, MapValues('string')]
        public array $spec_exclusions,
    ) {}
}
