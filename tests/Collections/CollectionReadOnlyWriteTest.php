<?php

namespace Splicewire\Beam\Tests\Collections;

use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Schemastud\DataSchemas\Migration\AcceptanceGate;
use Splicewire\Beam\Collections\CollectionWriter;
use Splicewire\Beam\Events\BeamParticlePersisted;
use Splicewire\Beam\Facades\Beam;
use Splicewire\Beam\Localization\CodedValidationException;
use Splicewire\Beam\Models\BeamParticle;
use Splicewire\Beam\Schema\Contracts\SchemaTargetResolver;
use Splicewire\Beam\Source\SourceGrant;
use Splicewire\Beam\Tests\TestCase;
use Splicewire\Beam\Write\Contracts\WriteGate;
use Splicewire\Beam\Write\Contracts\WriteGateStage;
use Splicewire\Beam\Write\Contracts\WriteStage;
use Splicewire\Beam\Write\ParticleWriter;
use Splicewire\Beam\Write\Stages\AuthorizeStage;
use Splicewire\Beam\Write\Stages\CollectionReadOnlyStage;
use Splicewire\Beam\Write\Stages\PersistStage;
use Splicewire\Beam\Write\WriteContext;
use Splicewire\Beam\Write\WriteNotAuthorized;

/** AMA22 B4: observe persisted rows and refusals through both canonical writer entry points. */
class CollectionReadOnlyWriteTest extends TestCase
{
    private const STEM = 'https://example.test/schemas/readonly-articles';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create(Beam::table('particles'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('schema_ref');
            $table->string('schema_id')->nullable();
            $table->string('migration_status')->nullable();
            $table->string('head_version')->nullable();
            $table->string('source_tier')->default('local');
            $table->json('payload');
            $table->json('meta')->nullable();
            $table->timestamps();
        });
        $this->app->instance(SchemaTargetResolver::class, new class implements SchemaTargetResolver
        {
            public function targetFor(string $recordType, ?int $version = null): array
            {
                return [
                    '$id' => self::schemaId(), 'type' => 'object',
                    'x-beam-collection' => ['label' => 'Articles', 'nameField' => 'title'],
                    'properties' => [
                        'title' => ['type' => 'string'],
                        'code' => ['type' => ['string', 'null'], 'readOnly' => true, 'default' => 'schema-default'],
                    ],
                ];
            }

            private static function schemaId(): string
            {
                return 'https://example.test/schemas/readonly-articles/1';
            }
        });
        $this->allowWrites();
        Event::fake();
    }

    private function allowWrites(): void
    {
        $this->app->instance(WriteGate::class, new class implements WriteGate
        {
            public function authorizes(Model|string $subject, array $payload, mixed $actor = null): bool
            {
                return true;
            }
        });
    }

    private function source(): SourceGrant
    {
        return SourceGrant::for('readonly-fixture', [self::STEM]);
    }

    private function record(): BeamParticle
    {
        return new BeamParticle(['schema_ref' => self::STEM.'/1']);
    }

    private function seedRecord(?string $code = 'stored'): BeamParticle
    {
        return app(ParticleWriter::class)->write($this->record(), ['title' => 'Original', 'code' => $code], $this->source());
    }

    private function assertReadOnlyRefusal(callable $write): void
    {
        try {
            $write();
            $this->fail('An ordinary actor must not write a read-only Collection field.');
        } catch (CodedValidationException $error) {
            $this->assertSame(['fields.code' => ['field_read_only']], $error->codes());
            $this->assertSame(422, $error->status);
        }
    }

    private function pipeline(array $stages): ParticleWriter
    {
        return new ParticleWriter(
            app(WriteGate::class), app(SchemaTargetResolver::class),
            app(AcceptanceGate::class), app(Dispatcher::class), $stages,
        );
    }

    public function test_create_refuses_a_read_only_value_before_persisting_or_emitting(): void
    {
        $this->assertReadOnlyRefusal(fn () => Beam::write($this->record(), ['title' => 'New', 'code' => 'authored'], 'author'));

        $this->assertSame(0, DB::table(Beam::table('particles'))->count());
        Event::assertNotDispatched(BeamParticlePersisted::class);
    }

    public function test_create_without_the_field_is_allowed(): void
    {
        $record = Beam::write($this->record(), ['title' => 'New'], 'author');

        $this->assertTrue($record->exists);
        $this->assertArrayNotHasKey('code', $record->fresh()->payload);
    }

    public function test_omission_carries_the_stored_value_instead_of_a_schema_default(): void
    {
        $record = $this->seedRecord();
        app(ParticleWriter::class)->write($record, ['title' => 'Updated'], 'author');

        $this->assertSame(['title' => 'Updated', 'code' => 'stored'], $record->fresh()->payload);
    }

    public function test_echoing_the_stored_value_is_allowed(): void
    {
        $record = $this->seedRecord();
        app(ParticleWriter::class)->write($record, ['title' => 'Echoed', 'code' => 'stored'], 'author');

        $this->assertSame('Echoed', $record->fresh()->payload['title']);
        $this->assertSame('stored', $record->fresh()->payload['code']);
    }

    public function test_change_is_refused_with_the_stored_row_unchanged(): void
    {
        $record = $this->seedRecord();
        Event::fake();
        $this->assertReadOnlyRefusal(fn () => app(ParticleWriter::class)->write($record, ['title' => 'Changed', 'code' => 'different'], 'author'));

        $this->assertSame(['title' => 'Original', 'code' => 'stored'], $record->fresh()->payload);
        Event::assertNotDispatched(BeamParticlePersisted::class);
    }

    public function test_explicit_null_cannot_clear_a_non_null_read_only_value(): void
    {
        $record = $this->seedRecord();
        $this->assertReadOnlyRefusal(fn () => Beam::write($record, ['title' => 'Changed', 'code' => null], 'author'));

        $this->assertSame('stored', $record->fresh()->payload['code']);
    }

    public function test_a_present_null_read_only_field_is_refused_on_create_too(): void
    {
        $this->assertReadOnlyRefusal(fn () => Beam::write($this->record(), ['title' => 'New', 'code' => null], 'author'));
        $this->assertSame(0, DB::table(Beam::table('particles'))->count());
    }

    public function test_omission_keeps_an_explicitly_stored_null_instead_of_the_default(): void
    {
        $record = $this->seedRecord(null);
        app(ParticleWriter::class)->write($record, ['title' => 'Updated'], 'author');

        $this->assertArrayHasKey('code', $record->fresh()->payload);
        $this->assertNull($record->fresh()->payload['code']);
    }

    public function test_an_ordinary_actor_cannot_replace_a_stored_null_with_a_value(): void
    {
        $record = $this->seedRecord(null);
        $this->assertReadOnlyRefusal(fn () => Beam::write($record, ['title' => 'Changed', 'code' => 'different'], 'author'));

        $this->assertNull($record->fresh()->payload['code']);
    }

    public function test_a_null_actor_is_still_checked_after_a_permissive_gate(): void
    {
        $this->assertReadOnlyRefusal(fn () => Beam::write($this->record(), ['title' => 'New', 'code' => 'anonymous'], null));
        $this->assertSame(0, DB::table(Beam::table('particles'))->count());
    }

    public function test_source_grant_can_create_and_change_the_field(): void
    {
        $record = $this->seedRecord();
        app(ParticleWriter::class)->write($record, ['title' => 'From source', 'code' => 'replaced'], $this->source());

        $this->assertSame('replaced', $record->fresh()->payload['code']);
    }

    public function test_a_dirty_in_memory_payload_does_not_replace_the_original_for_comparison(): void
    {
        $record = $this->seedRecord();
        $record->payload = ['title' => 'Dirty', 'code' => 'different'];
        $this->assertReadOnlyRefusal(fn () => Beam::write($record, ['title' => 'Dirty', 'code' => 'different'], 'author'));

        $this->assertSame('stored', $record->fresh()->payload['code']);
    }

    public function test_collection_writer_cannot_bypass_the_same_refusal(): void
    {
        $record = $this->seedRecord();
        $this->assertReadOnlyRefusal(fn () => app(CollectionWriter::class)->write($record, ['title' => 'Changed', 'code' => 'different'], 'author'));

        $this->assertSame('stored', $record->fresh()->payload['code']);
    }

    public function test_a_custom_persister_after_authorization_never_runs_before_the_guard(): void
    {
        $record = $this->seedRecord();
        $probe = (object) ['ran' => false];
        $persister = new class($probe) implements WriteStage
        {
            public function __construct(private object $probe) {}

            public function handle(WriteContext $context, Closure $next): WriteContext
            {
                $this->probe->ran = true;
                $context->model->payload = $context->payload;
                $context->model->save();

                return $next($context);
            }
        };
        $writer = $this->pipeline([new AuthorizeStage(app(WriteGate::class)), $persister, new PersistStage]);
        $this->assertReadOnlyRefusal(fn () => $writer->write($record, ['title' => 'Changed', 'code' => 'different'], 'author'));

        $this->assertFalse($probe->ran, 'The guard must precede even an unknown persisting stage.');
        $this->assertSame('stored', $record->fresh()->payload['code']);
    }

    public function test_a_gate_after_an_unmarked_stage_is_refused_at_construction(): void
    {
        $unmarked = new class implements WriteStage
        {
            public function handle(WriteContext $context, Closure $next): WriteContext
            {
                return $next($context);
            }
        };

        $this->expectException(LogicException::class);
        $this->pipeline([$unmarked, new AuthorizeStage(app(WriteGate::class)), new PersistStage]);
    }

    public function test_a_gate_after_persistence_is_refused_at_construction(): void
    {
        $this->expectException(LogicException::class);
        $this->pipeline([
            new AuthorizeStage(app(WriteGate::class)), new PersistStage,
            new AuthorizeStage(app(WriteGate::class)),
        ]);
    }

    public function test_a_caller_placed_guard_before_authorization_is_refused_at_construction(): void
    {
        $this->assertTrue(class_exists(CollectionReadOnlyStage::class), 'The canonical Collection write guard must exist.');

        $this->expectException(LogicException::class);
        $this->pipeline([
            new CollectionReadOnlyStage(app(SchemaTargetResolver::class)),
            new AuthorizeStage(app(WriteGate::class)), new PersistStage,
        ]);
    }

    public function test_a_caller_placed_late_guard_moves_before_a_custom_persister(): void
    {
        $this->assertTrue(class_exists(CollectionReadOnlyStage::class), 'The canonical Collection write guard must exist.');
        $record = $this->seedRecord();
        $probe = (object) ['ran' => false];
        $persister = new class($probe) implements WriteStage
        {
            public function __construct(private object $probe) {}

            public function handle(WriteContext $context, Closure $next): WriteContext
            {
                $this->probe->ran = true;
                $context->model->payload = $context->payload;
                $context->model->save();

                return $next($context);
            }
        };
        $writer = $this->pipeline([
            new AuthorizeStage(app(WriteGate::class)), $persister,
            new CollectionReadOnlyStage(app(SchemaTargetResolver::class)),
        ]);

        $this->assertReadOnlyRefusal(fn () => $writer->write($record, ['title' => 'Changed', 'code' => 'different'], 'author'));
        $this->assertFalse($probe->ran);
        $this->assertSame('stored', $record->fresh()->payload['code']);
    }

    public function test_a_marked_custom_gate_refuses_before_the_field_policy_is_revealed(): void
    {
        $this->assertTrue(interface_exists(WriteGateStage::class), 'A custom admission gate needs an explicit stage contract.');
        $gate = new class implements WriteGateStage
        {
            public function handle(WriteContext $context, Closure $next): WriteContext
            {
                throw new LogicException('The fixture gate denied this write.');
            }
        };
        $writer = $this->pipeline([new AuthorizeStage(app(WriteGate::class)), $gate, new PersistStage]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The fixture gate denied this write.');
        $writer->write($this->record(), ['title' => 'New', 'code' => 'authored'], 'author');
    }

    public function test_an_unmarked_custom_authorization_stage_is_after_the_guard_as_disclosed(): void
    {
        $unmarked = new class implements WriteStage
        {
            public function handle(WriteContext $context, Closure $next): WriteContext
            {
                throw new LogicException('The unmarked fixture would deny this write.');
            }
        };
        $writer = $this->pipeline([new AuthorizeStage(app(WriteGate::class)), $unmarked, new PersistStage]);

        $this->assertReadOnlyRefusal(fn () => $writer->write($this->record(), ['title' => 'New', 'code' => 'authored'], 'author'));
        $this->assertSame(0, DB::table(Beam::table('particles'))->count());
    }

    public function test_a_read_only_annotation_on_a_non_collection_keeps_existing_write_behavior(): void
    {
        $this->app->instance(SchemaTargetResolver::class, new class implements SchemaTargetResolver
        {
            public function targetFor(string $recordType, ?int $version = null): array
            {
                return [
                    'type' => 'object',
                    'properties' => ['title' => ['type' => 'string'], 'code' => ['type' => 'string', 'readOnly' => true]],
                ];
            }
        });

        $record = Beam::write($this->record(), ['title' => 'Ordinary schema', 'code' => 'authored'], 'author');
        $this->assertSame('authored', $record->fresh()->payload['code']);
    }

    public function test_authorization_refuses_before_the_read_only_policy_even_for_a_source_grant(): void
    {
        $this->app->instance(WriteGate::class, new class implements WriteGate
        {
            public function authorizes(Model|string $subject, array $payload, mixed $actor = null): bool
            {
                return false;
            }
        });

        foreach (['author', null, SourceGrant::none('not-authorized')] as $actor) {
            try {
                app(ParticleWriter::class)->write($this->record(), ['title' => 'New', 'code' => 'authored'], $actor);
                $this->fail('A read-only exemption must never bypass the write gate.');
            } catch (WriteNotAuthorized) {
                $this->assertSame(0, DB::table(Beam::table('particles'))->count());
            }
        }
        Event::assertNotDispatched(BeamParticlePersisted::class);
    }

    /** Root 89edd62b: named exception, owner to confirm; a rejection becomes a follow-on fold. */
    public function test_revert_to_can_restore_an_older_read_only_value_as_the_provisional_exception(): void
    {
        Schema::create('activity_log', function (Blueprint $table): void {
            $table->id();
            $table->string('log_name')->nullable()->index();
            $table->text('description');
            $table->nullableUuidMorphs('subject', 'subject');
            $table->string('event')->nullable();
            $table->nullableUuidMorphs('causer', 'causer');
            $table->json('attribute_changes')->nullable();
            $table->json('properties')->nullable();
            $table->timestamps();
        });
        $record = $this->seedRecord('earlier');
        $old = ['payload' => $record->payload];
        app(ParticleWriter::class)->write($record, ['title' => 'From source', 'code' => 'later'], $this->source());
        $revision = $record->recordRevision($old, ['payload' => $record->payload], 'source update');

        $restored = $record->revertTo($revision);

        $this->assertSame('earlier', $restored->fresh()->payload['code']);
    }
}
