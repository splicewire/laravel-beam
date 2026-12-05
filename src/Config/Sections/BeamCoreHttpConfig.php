<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.core /http` ({@see BeamCoreSection}).
 */
class BeamCoreHttpConfig extends Data
{
    public function __construct(
        #[Title('Response envelope'), Description('The response envelope class. The default returns a plain data body; the response-body envelope adds success and message.'), ConfigKey]
        public string $envelope,
    ) {}
}
