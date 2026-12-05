<?php

namespace Splicewire\Beam\Events;

use Rushing\Popcorn\Registries\Registrar;
use Rushing\Popcorn\Registries\Registry;
use Splicewire\Beam\Particle\Backing\BackingResolver;
use Splicewire\Beam\Particle\ParticleResourceRegistry;
use Splicewire\Beam\Webhooks\Data\ParticlePersistedData;

/**
 * Registers one `{resource}.persisted` entry for every writable model-backed particle resource.
 *
 * A write carries the key of the resource it went through when the caller knows it (the resource API
 * and the Frame resource door do), and the listener names the event from that key, else from the one
 * writable resource backed by the model. The mark reads the SAME resolver method as the dispatch
 * ({@see ParticlePersistedEventResolver::resourceKeyFor()}), asked as a write through this resource's
 * own door: so every entry is marked, and an event that fires is always selectable
 * (owner-review-20261112 33 Q33-1 addendum; ai-maturity-angle 03 ruling 1 (round 13)).
 *
 * The description tells the two cases apart. A model only this resource writes emits on every write;
 * a model several resources share emits only for writes through this resource's API or Frame door, and
 * any other write to it emits nothing.
 *
 * Webhooks receive it in the unchanged hook envelope with the declared thin body
 * ({@see ParticlePersistedData}: `resource`, `id`). `record` is held for the owner (03 ruling 4).
 *
 * Registration stays eager: `EventTypeRegistry::all()` remains a read of declarations, not a generator.
 */
class ParticlePersistedEventRegistrar implements Registrar
{
    /** An entry no keyed door would emit. Unreachable while every writable resource has an API door; kept so the mark never lies. */
    public const DESCRIPTION = 'Catalog-only: no write through this resource emits this event.';

    public const UNIQUE_DESCRIPTION = 'Every write to the record emits it.';

    public const SHARED_DESCRIPTION = 'Its model is shared with another resource: only writes through this resource\'s API or Frame door emit it, and other writes to the model emit nothing.';

    public const DELIVERY_DESCRIPTION = 'Delivered in process and to subscribed webhooks; the webhook data is resource and id, and occurredAt is the write time. A record field, when it ships, is the record\'s state at delivery, not a snapshot of the write.';

    public const RECORD_DESCRIPTION = 'record was written through the beam write pipeline.';

    private ParticlePersistedEventResolver $resolver;

    public function __construct(private ParticleResourceRegistry $resources, ?BackingResolver $backings = null)
    {
        $this->resolver = new ParticlePersistedEventResolver($resources, $backings);
    }

    public function fill(Registry $registry): void
    {
        foreach ($this->resources->all() as $resource) {
            $model = $this->resolver->writableModelFor($resource);

            if ($model === null) {
                continue;
            }

            $name = "{$resource->key}.persisted";
            $deliveredInProcess = $this->resolver->eventNameFor($model, (string) $resource->key) === $name;
            $shared = $this->resolver->resourceKeyFor($model) === null;
            $deliveryDescription = ! $deliveredInProcess
                ? self::DESCRIPTION
                : ($shared ? self::SHARED_DESCRIPTION : self::UNIQUE_DESCRIPTION).' '.self::DELIVERY_DESCRIPTION;

            $registry->register(
                new EventType(
                    name: $name,
                    subject: $model,
                    payload: ParticlePersistedData::class,
                    description: 'A '.$resource->key.' '.self::RECORD_DESCRIPTION.' '.$deliveryDescription,
                    deliveredInProcess: $deliveredInProcess,
                ),
                null,
                self::class,
            );
        }
    }

    public function source(): string
    {
        return 'BeamParticlePersisted, expanded per writable particle resource';
    }
}
