<?php

namespace Splicewire\Beam\Data;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The public wire shape of one import run: what a host's intake hands back for a queued file import,
 * and what its run endpoint answers while the client polls. `@splicewire/beam-ingest` types its
 * progress UI against this class's generated `Splicewire.Beam.Data.IngestRunData`, emitted to
 * `@splicewire/beam-resources/types/ingest` (fail-closed-guards 04).
 *
 * It is profile-blind on purpose: no `#[ParticleResource]`, no backing model and no `fromModel()`.
 * The model that records a run is the host's, so the host's own class extends this one and declares
 * the resource and the projection there (Tower's `Splicewire\Tower\Data\IngestRunData`). Extending
 * keeps one wire shape with two names; it never aliases. `status` stays a string so a public consumer
 * never needs the host's status enum.
 */
#[TypeScript]
#[Title('Import run')]
class IngestRunData extends BeamData
{
    public function __construct(
        public string $id,

        #[Description('What produced this run, such as `spreadsheet` for a queued file import.')]
        public string $kind,

        #[Description('One of `pending`, `running`, `completed`, `failed`.')]
        public string $status,

        #[Description('The original name of the file being imported.')]
        public ?string $fileName = null,

        #[Description('When the reader opened the file (ISO 8601). Null while the run is still `pending`.')]
        public ?string $startedAt = null,

        #[Description('When the run finished, successfully or not (ISO 8601).')]
        public ?string $finishedAt = null,

        #[Description('The row the reader has most recently processed.')]
        public ?int $currentRow = null,

        #[Description('Total rows in the file, known once the reader has opened it.')]
        public ?int $totalRows = null,

        #[Description('The failure reason when `status` is `failed`.')]
        public ?string $error = null,

        #[Description('True once the reader has opened the file.')]
        public bool $started = false,

        #[Description('True once the run has finished.')]
        public bool $finished = false,
    ) {}
}
