<?php

namespace Splicewire\Beam\Tests\Events;

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Splicewire\Beam\Events\BeamEvent;
use Splicewire\Beam\Events\BeamEventOccurred;
use Splicewire\Beam\Events\BeamParticlePersisted;
use Splicewire\Beam\Events\EventTypeRegistry;
use Splicewire\Beam\Events\ParticlePersistedEventRegistrar;
use Splicewire\Beam\Events\ResourceKeyOracle;
use Splicewire\Beam\Facades\Beam;
use Splicewire\Beam\Models\BeamParticle;
use Splicewire\Beam\Models\Hook;
use Splicewire\Beam\Particle\ParticleResource;
use Splicewire\Beam\Particle\ParticleResourceRegistry;
use Splicewire\Beam\Tests\TestCase;
use Splicewire\Beam\Webhooks\Data\ParticlePersistedData;
use Splicewire\Beam\Webhooks\DispatchWebhookJob;
use Splicewire\Beam\Webhooks\HookDeliveryEnvelope;

/**
 * ai-maturity-angle ticket 17: `{resource}.persisted` is delivered in process (with the write payload,
 * once) and to subscribed webhooks (with the thin body `resource`, `id`). A write carries its resource
 * key; a keyless write names the one writable resource backed by its model, and a keyless write to a
 * shared model emits nothing. `record` stays unbuilt (03 ruling 4, owner hold).
 *
 * No real outbound call: `Bus::fake()` holds every `DispatchWebhookJob`, and every hook endpoint is
 * `http://l20-sink.invalid` (coord 13:59Z R1 guard 3).
 */
class ParticlePersistedDeliveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $migration = require __DIR__.'/../../database/migrations/shared/create_beam_hooks_table.php.stub';
        $migration->up();

        app(ParticleResourceRegistry::class)->register(new ParticleResource(
            key: 'widgets',
            backing: PersistedTestParticle::class,
            frame: false,
        ));

        Bus::fake();
    }

    private function catalog(): EventTypeRegistry
    {
        $registry = new EventTypeRegistry(new ResourceKeyOracle($this->app));
        $registry->attach(new ParticlePersistedEventRegistrar(app(ParticleResourceRegistry::class)));

        return $registry;
    }

    private function shareTheModel(): void
    {
        app(ParticleResourceRegistry::class)->register(new ParticleResource(
            key: 'other-widgets',
            backing: PersistedTestParticle::class,
            frame: false,
        ));
    }

    private function hook(string $event): Hook
    {
        return Hook::create([
            'endpoint' => 'http://l20-sink.invalid/hooks',
            'secret' => Hook::mintSecret(),
            'events' => [$event],
        ]);
    }

    private function particle(string $id): PersistedTestParticle
    {
        return (new PersistedTestParticle)->forceFill(['id' => $id]);
    }

    public function test_an_annotated_event_carries_the_in_process_delivery_declaration(): void
    {
        $type = (new BeamEvent(
            name: 'widgets.changed',
            subject: PersistedTestParticle::class,
            deliveredInProcess: true,
        ))->toEventType();

        $this->assertTrue($type->deliveredInProcess);
    }

    public function test_the_unique_model_entry_is_marked_and_declares_the_thin_body(): void
    {
        $type = $this->catalog()->find('widgets.persisted');

        $this->assertNotNull($type);
        $this->assertTrue($type->deliveredInProcess);
        $this->assertSame(ParticlePersistedData::class, $type->payload);
        $this->assertStringContainsString(ParticlePersistedEventRegistrar::UNIQUE_DESCRIPTION, $type->description);
        $this->assertStringContainsString('occurredAt is the write time', $type->description);
        $this->assertStringContainsString('state at delivery, not a snapshot of the write', $type->description);
    }

    public function test_a_keyless_write_fires_the_in_process_event_once_with_the_write_payload_and_delivers_the_thin_body(): void
    {
        $hook = $this->hook('widgets.persisted');
        Event::fake([BeamEventOccurred::class]);

        event(new BeamParticlePersisted($this->particle('p-1'), ['title' => 'a widget']));

        Event::assertDispatchedTimes(BeamEventOccurred::class, 1);
        Event::assertDispatched(BeamEventOccurred::class, fn (BeamEventOccurred $event) => $event->eventName === 'widgets.persisted'
                && $event->subject instanceof PersistedTestParticle
                && $event->payload === ['title' => 'a widget']
        );
        Bus::assertDispatchedTimes(DispatchWebhookJob::class, 1);
        Bus::assertDispatched(DispatchWebhookJob::class, function (DispatchWebhookJob $job) use ($hook) {
            $envelope = HookDeliveryEnvelope::forDelivery($job->delivery);

            return $job->delivery->event === 'widgets.persisted'
                && $job->delivery->hookId === (string) $hook->id
                && $job->delivery->endpoint === 'http://l20-sink.invalid/hooks'
                && $job->delivery->payload === ['resource' => 'widgets', 'id' => 'p-1']
                && $envelope->event === 'widgets.persisted'
                && $envelope->data === ['resource' => 'widgets', 'id' => 'p-1']
                && ! array_key_exists('record', $envelope->data)
                && $job->delivery->occurredAt !== null;
        });
    }

    public function test_a_shared_model_marks_both_entries_and_a_keyless_write_emits_nothing(): void
    {
        $this->shareTheModel();
        $this->hook('widgets.persisted');
        $this->hook('other-widgets.persisted');

        foreach (['widgets.persisted', 'other-widgets.persisted'] as $name) {
            $type = $this->catalog()->find($name);
            $this->assertNotNull($type);
            $this->assertTrue($type->deliveredInProcess);
            $this->assertStringContainsString(ParticlePersistedEventRegistrar::SHARED_DESCRIPTION, $type->description);
        }

        Event::fake([BeamEventOccurred::class]);
        event(new BeamParticlePersisted($this->particle('p-1'), ['title' => 'keyless']));
        event(new BeamParticlePersisted((new UnregisteredTestParticle)->forceFill(['id' => 'u-1']), ['title' => 'unregistered']));

        Event::assertNotDispatched(BeamEventOccurred::class);
        Bus::assertNotDispatched(DispatchWebhookJob::class);
    }

    public function test_a_keyed_write_to_a_shared_model_emits_for_the_carried_resource_only(): void
    {
        $this->shareTheModel();
        $this->hook('widgets.persisted');
        $other = $this->hook('other-widgets.persisted');
        Event::fake([BeamEventOccurred::class]);

        event(new BeamParticlePersisted($this->particle('p-1'), ['title' => 'keyed'], null, 'other-widgets'));

        Event::assertDispatchedTimes(BeamEventOccurred::class, 1);
        Event::assertDispatched(BeamEventOccurred::class, fn (BeamEventOccurred $event) => $event->eventName === 'other-widgets.persisted');
        Bus::assertDispatchedTimes(DispatchWebhookJob::class, 1);
        Bus::assertDispatched(DispatchWebhookJob::class, fn (DispatchWebhookJob $job) => $job->delivery->hookId === (string) $other->id
            && $job->delivery->payload === ['resource' => 'other-widgets', 'id' => 'p-1']);
    }

    public function test_a_carried_key_that_does_not_write_the_model_emits_nothing(): void
    {
        $this->hook('widgets.persisted');
        Event::fake([BeamEventOccurred::class]);

        event(new BeamParticlePersisted($this->particle('p-1'), ['title' => 'forged key'], null, 'not-a-resource'));

        Event::assertNotDispatched(BeamEventOccurred::class);
        Bus::assertNotDispatched(DispatchWebhookJob::class);
    }

    public function test_a_host_without_the_hooks_table_still_fires_in_process_and_never_throws(): void
    {
        Schema::drop(Beam::table('hooks'));
        Event::fake([BeamEventOccurred::class]);

        event(new BeamParticlePersisted($this->particle('p-1'), ['title' => 'no hooks table']));

        Event::assertDispatchedTimes(BeamEventOccurred::class, 1);
        Bus::assertNotDispatched(DispatchWebhookJob::class);
    }

    public function test_an_unsaved_record_fires_in_process_but_delivers_no_webhook(): void
    {
        $this->hook('widgets.persisted');
        Event::fake([BeamEventOccurred::class]);

        event(new BeamParticlePersisted(new PersistedTestParticle, ['title' => 'no key']));

        Event::assertDispatchedTimes(BeamEventOccurred::class, 1);
        Bus::assertNotDispatched(DispatchWebhookJob::class);
    }
}

class PersistedTestParticle extends BeamParticle {}

class UnregisteredTestParticle extends BeamParticle {}
