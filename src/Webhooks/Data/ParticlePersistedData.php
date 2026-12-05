<?php

namespace Splicewire\Beam\Webhooks\Data;

use Schemastud\DataSchemas\Attributes\Description;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;
use Splicewire\Beam\Data\BeamData;

/**
 * The declared webhook body of a `{resource}.persisted` delivery: the `data` slot of the unchanged
 * {@see \Splicewire\Beam\Webhooks\HookDeliveryEnvelope} (ai-maturity-angle 03 rulings 2 and 3). It is
 * the catalog entry's `payload` class, so the shape is declared before anything fires.
 *
 * Thin by ruling: `resource` and `id` only. A receiver that needs the record fetches it through the
 * API under its own token, so it sees exactly what its own scope allows. The `record` field (the
 * resource's declared read output, rendered in the delivery job as the hook's stored owner) is held
 * until the owner confirms the stored-owner re-check (03 ruling 4) and is deliberately absent here.
 *
 * No version field: changes are additive, and a breaking change is a new event name.
 */
#[TypeScript]
class ParticlePersistedData extends BeamData
{
    public function __construct(
        #[Description('The resource key the write went through, spelled as the catalog spells it.')]
        public string $resource,

        #[Description('The written record\'s key.')]
        public string $id,
    ) {}
}
