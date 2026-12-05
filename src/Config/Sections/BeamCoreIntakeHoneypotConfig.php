<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.core /intake/honeypot` ({@see BeamCoreSection}).
 */
class BeamCoreIntakeHoneypotConfig extends Data
{
    public function __construct(
        #[Title('Enabled'), Description('Silently drop a submission whose honeypot field is filled in. An empty or missing field passes.'), ConfigKey]
        public bool $enabled,
        #[Title('Field name'), Description('The name of the hidden honeypot field.'), ConfigKey]
        public string $field,
    ) {}
}
