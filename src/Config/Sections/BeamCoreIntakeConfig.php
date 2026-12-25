<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\ArrayItems;
use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\MapValues;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.core /intake` ({@see BeamCoreSection}).
 */
class BeamCoreIntakeConfig extends Data
{
    /**
     * @phpstan-param  array<string, string>  $slugs
     * @phpstan-param  list<string>  $public_schemas
     */
    public function __construct(
        #[Title('Enabled'), Description('Mount the public intake endpoint. Off by default.'), ConfigKey]
        public bool $enabled,
        #[Title('Intake slugs'), Description('URL slugs mapped to the schema each one submits to. A slug not listed, and not itself a schema, is not found.'), ConfigKey, MapValues('string')]
        public array $slugs,
        #[Title('Public schemas'), Description('The schemas anyone may submit to. Empty: nothing is publicly submittable. A schema not listed is refused.'), ConfigKey, ArrayItems('string')]
        public array $public_schemas,
        #[Title('Honeypot'), Description('A hidden form field that catches bots.'), ConfigKey]
        public BeamCoreIntakeHoneypotConfig $honeypot,
        #[Title('Rate limit'), Description('Submissions allowed per client, as attempts,minutes.'), ConfigKey]
        public string $throttle,
    ) {}
}
