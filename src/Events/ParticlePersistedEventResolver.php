<?php

namespace Splicewire\Beam\Events;

use Splicewire\Beam\Particle\Backing\BackingResolver;
use Splicewire\Beam\Particle\Backing\WritesRecords;
use Splicewire\Beam\Particle\ParticleResource;
use Splicewire\Beam\Particle\ParticleResourceRegistry;

/** Shares the persisted-event catalog mark and runtime mapping rule. */
class ParticlePersistedEventResolver
{
    private BackingResolver $backings;

    public function __construct(private ParticleResourceRegistry $resources, ?BackingResolver $backings = null)
    {
        $this->backings = $backings ?? new BackingResolver;
    }

    /**
     * A model class only has a catalogable persisted event when its resource is writable and model-backed.
     *
     * @return class-string|null
     */
    public function writableModelFor(ParticleResource $resource): ?string
    {
        if (! $this->backings->hasCapability($resource->backing, WritesRecords::class)) {
            return null;
        }

        return $resource->modelClass();
    }

    /**
     * The resource a write of `$model` emits `{resource}.persisted` for, or null when it emits nothing.
     *
     * The ONE rule both the catalog mark ({@see ParticlePersistedEventRegistrar}) and the runtime
     * dispatch ({@see ParticlePersistedEventListener}) read, so an event that fires is always marked
     * (owner-review-20261112 33 Q33-1 addendum; ai-maturity-angle 03 ruling 1):
     *
     *  - a carried key wins, when it names a writable resource backed by this model. A carried key that
     *    does not is refused (null), never re-guessed from the model;
     *  - with no key, the one writable resource backed by the model;
     *  - a keyless write to a model two writable resources share emits nothing.
     */
    public function resourceKeyFor(string $model, ?string $resource = null): ?string
    {
        $matches = [];

        foreach ($this->resources->all() as $candidate) {
            if ($this->writableModelFor($candidate) === $model) {
                $matches[] = (string) $candidate->key;
            }
        }

        if ($resource !== null) {
            return in_array($resource, $matches, true) ? $resource : null;
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    /** The event name {@see resourceKeyFor()} decides, or null when the write emits nothing. */
    public function eventNameFor(string $model, ?string $resource = null): ?string
    {
        $key = $this->resourceKeyFor($model, $resource);

        return $key === null ? null : $key.'.persisted';
    }

    /** The event name a keyless write of this model emits, or null when no unique writable resource owns it. */
    public function eventNameForModel(string $model): ?string
    {
        return $this->eventNameFor($model);
    }
}
