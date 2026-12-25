<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\ArrayItems;
use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.core /tailwind` ({@see BeamCoreSection}).
 */
class BeamCoreTailwindConfig extends Data
{
    /**
     * @phpstan-param  list<string>  $css_roots
     * @phpstan-param  list<string>  $vite_configs
     * @phpstan-param  list<string>  $plugin_markers
     */
    public function __construct(
        #[Title('CSS roots'), Description('Directories searched for Tailwind entry stylesheets.'), ConfigKey, ArrayItems('string')]
        public array $css_roots,
        #[Title('Vite configs'), Description('Vite config files checked for a derived source list.'), ConfigKey, ArrayItems('string')]
        public array $vite_configs,
        #[Title('Plugin markers'), Description('Names whose presence in a Vite config means the source list is derived.'), ConfigKey, ArrayItems('string')]
        public array $plugin_markers,
        #[Title('File limit'), Description('The most files one scan reads.'), ConfigKey]
        public int $file_cap,
    ) {}
}
