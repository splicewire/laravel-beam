<?php

namespace Splicewire\Beam\Events;

use Illuminate\Support\Facades\Log;
use Splicewire\Beam\Models\Hook;
use Splicewire\Beam\Webhooks\Data\ParticlePersistedData;
use Splicewire\Beam\Webhooks\HookEmitter;

/**
 * Maps the generic writer signal to its `{resource}.persisted` event and delivers it in process and to
 * subscribed webhooks (ai-maturity-angle 03 rulings 1, 2, 3 and 6).
 *
 * The resource is the key the write carried, else the one writable resource backed by the model; a
 * keyless write to a shared model emits nothing. {@see ParticlePersistedEventResolver::resourceKeyFor()}
 * decides it, and the catalog mark reads the same method.
 *
 * `BeamEventOccurred` fires ONCE per write, here, with the write payload its in-process listeners have
 * always received. Webhooks get the declared thin body ({@see ParticlePersistedData}) through
 * {@see HookEmitter::deliver()}, which does not fire the signal a second time. `occurredAt` is taken
 * once, here, at the write.
 *
 * The webhook half waits for the outermost commit of the record's connection (`afterCommit`): a write
 * that an outer transaction rolls back sends nothing. The in-process signal is not deferred.
 *
 * Delivery never fails the write: a host that never published the hooks migration delivers nothing,
 * and any other failure is logged and dropped, as {@see HookEmitter} does per hook.
 */
class ParticlePersistedEventListener
{
    public function __construct(private ParticlePersistedEventResolver $resolver) {}

    public function handle(BeamParticlePersisted $persisted): void
    {
        $resource = $this->resolver->resourceKeyFor($persisted->record::class, $persisted->resource);

        if ($resource === null) {
            return;
        }

        $eventName = $resource.'.persisted';
        $occurredAt = now()->toIso8601String();

        BeamEventOccurred::dispatch($eventName, $persisted->record, $persisted->payload);

        $this->deliver($eventName, $resource, $persisted, $occurredAt);
    }

    private function deliver(string $eventName, string $resource, BeamParticlePersisted $persisted, string $occurredAt): void
    {
        $id = $persisted->record->getKey();

        if ($id === null) {
            return;
        }

        try {
            // ama17 review F1: send on the OUTERMOST commit of the record's connection. A write inside an outer
            // transaction (an after-persist hook's nested write, a host DB::transaction) only reaches a savepoint
            // before EmitStage runs; a later rollback must send nothing, and a worker must never POST before the
            // row is visible. afterCommit runs at once when no transaction is open, so a top-level write is
            // unchanged, and it is dropped on rollback (the ConfigOverrideStore publish() precedent).
            $persisted->record->getConnection()->afterCommit(
                fn () => $this->send($eventName, $resource, $persisted, $occurredAt, (string) $id),
            );
        } catch (\Throwable $e) {
            $this->report($eventName, $e);
        }
    }

    private function send(string $eventName, string $resource, BeamParticlePersisted $persisted, string $occurredAt, string $id): void
    {
        try {
            $hooks = new Hook;

            if (! $hooks->getConnection()->getSchemaBuilder()->hasTable($hooks->getTable())) {
                return;
            }

            app(HookEmitter::class)->deliver(
                $eventName,
                (new ParticlePersistedData(resource: $resource, id: $id))->toArray(),
                $persisted->record,
                $occurredAt,
            );
        } catch (\Throwable $e) {
            $this->report($eventName, $e);
        }
    }

    private function report(string $eventName, \Throwable $e): void
    {
        Log::warning('Beam could not deliver a persisted event to webhooks.', [
            'event' => $eventName,
            'reason' => $e->getMessage(),
        ]);
    }
}
