<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.client /sources` ({@see BeamClientSection}).
 */
class BeamClientSourcesConfig extends Data
{
    public function __construct(
        #[Title('Tenant source'), Description('The route manifest source class for the primary (tenant) realm. Default: the mounted particle routes.'), ConfigKey(env: 'BEAM_CLIENT_TENANT_SOURCE')]
        public string $defaults,
        #[Title('Operator source'), Description('The route manifest source class for the operator realm. Unset: no operator hooks are generated.'), ConfigKey(env: 'BEAM_CLIENT_OPERATOR_SOURCE')]
        public ?string $operator,
    ) {}
}
