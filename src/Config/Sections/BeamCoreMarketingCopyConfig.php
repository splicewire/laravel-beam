<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\ArrayItems;
use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.core /marketing_copy` ({@see BeamCoreSection}).
 */
class BeamCoreMarketingCopyConfig extends Data
{
    /**
     * @phpstan-param  list<string>  $paths
     * @phpstan-param  list<string>  $providers
     * @phpstan-param  list<string>  $attribute_namespaces
     */
    public function __construct(
        #[Title('Copy files'), Description('File patterns holding marketing copy.'), ConfigKey, ArrayItems('string')]
        public array $paths,
        #[Title('Copy providers'), Description('Classes that supply marketing copy that is not a file.'), ConfigKey, ArrayItems('string')]
        public array $providers,
        #[Title('Attribute namespaces'), Description('Extra namespaces searched for an attribute a code sample names.'), ConfigKey, ArrayItems('string')]
        public array $attribute_namespaces,
    ) {}
}
