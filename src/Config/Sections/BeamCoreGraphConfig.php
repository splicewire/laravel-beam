<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.core /graph` ({@see BeamCoreSection}).
 */
class BeamCoreGraphConfig extends Data
{
    public function __construct(
        #[Title('Maximum depth'), Description('The deepest a graph read may traverse.'), ConfigKey(env: 'BEAM_CORE_GRAPH_MAX_DEPTH')]
        public int $max_depth,
        #[Title('Maximum nodes'), Description('The most nodes a graph read may return.'), ConfigKey(env: 'BEAM_CORE_GRAPH_MAX_NODES')]
        public int $max_nodes,
    ) {}
}
