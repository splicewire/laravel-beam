<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `beam.brand /contact` ({@see BeamBrandSection}).
 */
class BeamBrandContactConfig extends Data
{
    public function __construct(
        #[Title('Sales contact'), Description('The address the upsell offers for a sales-led plan. Unset: the upsell offers no contact.'), ConfigKey(env: 'BEAM_BRAND_CONTACT_SALES')]
        public ?string $sales,
    ) {}
}
