<?php

namespace Splicewire\Beam\Tests\Data;

use ReflectionClass;
use Spatie\TypeScriptTransformer\Actions\TransformTypesAction;
use Spatie\TypeScriptTransformer\Data\WritingContext;
use Spatie\TypeScriptTransformer\PhpNodes\PhpClassNode;
use Spatie\TypeScriptTransformer\Transformers\AttributedClassTransformer;
use Splicewire\Beam\Data\IngestRunData;
use Splicewire\Beam\Particle\Attributes\ParticleResource;
use Splicewire\Beam\Tests\TestCase;

uses(TestCase::class);

// fail-closed-guards 04: the public wire owner beam-ingest types against. Eleven keys, camel on the wire.
const INGEST_RUN_WIRE_KEYS = [
    'id', 'kind', 'status', 'fileName', 'startedAt', 'finishedAt',
    'currentRow', 'totalRows', 'error', 'started', 'finished',
];

it('carries exactly the eleven wire keys, with the defaults a pending run reads', function () {
    $run = IngestRunData::from(['id' => '7', 'kind' => 'spreadsheet', 'status' => 'pending']);

    expect(array_keys($run->toArray()))->toBe(INGEST_RUN_WIRE_KEYS)
        ->and($run->toArray())->toMatchArray([
            'fileName' => null, 'currentRow' => null, 'error' => null, 'started' => false, 'finished' => false,
        ]);
});

it('stays profile-blind: no resource declaration and no model projection', function () {
    $class = new ReflectionClass(IngestRunData::class);

    expect($class->getAttributes(ParticleResource::class))->toBeEmpty()
        ->and($class->hasMethod('fromModel'))->toBeFalse();
});

it('generates a TypeScript shape with a string status', function () {
    $transformed = (new TransformTypesAction)->execute(
        [new AttributedClassTransformer],
        [PhpClassNode::fromReflection(new ReflectionClass(IngestRunData::class))],
    );
    $typescript = $transformed[0]->getNode()->write(new WritingContext([]));

    expect($typescript)->toContain(
        'id: string', 'kind: string', 'status: string', 'fileName: string | null', 'startedAt: string | null',
        'finishedAt: string | null', 'currentRow: number | null', 'totalRows: number | null', 'error: string | null',
        'started: boolean', 'finished: boolean',
    );
});
