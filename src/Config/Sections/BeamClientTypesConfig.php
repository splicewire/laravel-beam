<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.client /types` ({@see BeamClientSection}).
 */
class BeamClientTypesConfig extends Data
{
    public function __construct(
        #[Title('Types directory'), Description('The directory the TypeScript type tree is written to. It must match the host\'s type writer.'), ConfigKey(env: 'BEAM_CLIENT_TYPES_DIR')]
        public string $dir,
        #[Title('Type tree file'), Description('The file name of the generated type tree in that directory.'), ConfigKey(env: 'BEAM_CLIENT_TYPES_SOURCE')]
        public string $source,
        #[Title('Contributed types file'), Description('The file name the contributed types are written to, beside the type tree.'), ConfigKey(env: 'BEAM_CLIENT_TYPES_CONTRIBUTED')]
        public string $out,
    ) {}
}
