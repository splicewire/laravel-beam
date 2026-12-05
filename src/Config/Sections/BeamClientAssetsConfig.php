<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\ArrayItems;
use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.client /assets` ({@see BeamClientSection}).
 */
class BeamClientAssetsConfig extends Data
{
    /**
     * @param  list<string>  $generators
     */
    public function __construct(
        #[Title('Generators'), Description('The commands the asset pipeline runs, in dependency order. A command this host does not register is skipped with a note.'), ConfigKey, ArrayItems('string')]
        public array $generators,
    ) {}
}
