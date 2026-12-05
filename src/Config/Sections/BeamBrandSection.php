<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Splicewire\Beam\Config\Attributes\ConfigKey;
use Splicewire\Beam\Config\Attributes\ConfigRoot;
use Splicewire\Beam\Config\ConfigSection;

/**
 * `beam.brand` as a Config Section (ADR-0245; config-sections ticket 13): the family's one brand declaration, read by
 * `BrandData::current()`. Every key is deploy-only and not overridable, as generated; each is a string an install sets
 * once in its environment.
 */
#[ConfigRoot(root: 'beam.brand', title: 'Brand', description: 'The product name, logo and wording this install shows its users.')]
class BeamBrandSection extends ConfigSection
{
    public function __construct(
        #[Title('Product name'), Description('The product name users see. Unset: the application name.'), ConfigKey(env: 'BEAM_BRAND_NAME')]
        public ?string $name,
        #[Title('Logo'), Description('A URL or public path to the logo. Unset: no logo, and the name is drawn instead.'), ConfigKey(env: 'BEAM_BRAND_LOGO')]
        public ?string $logo,
        #[Title('Page title template'), Description('The browser page title, with :title and :name placeholders. Unset: each renderer uses its own.'), ConfigKey(env: 'BEAM_BRAND_TITLE_TEMPLATE')]
        public ?string $title_template,
        #[Title('Legal entity'), Description('The company that processes end-user data on this install, named in the processor statement. Unset: the statement names no company.'), ConfigKey(env: 'BEAM_BRAND_LEGAL_ENTITY')]
        public ?string $legal_entity,
        #[Title('Passkey sentence'), Description('The sentence on the passkey card, shown as written. Unset: a neutral sentence built from the product name.'), ConfigKey(env: 'BEAM_BRAND_PASSKEY_COPY')]
        public ?string $passkey_copy,
        #[Title('Contact'), Description('How a buyer reaches this install.'), ConfigKey]
        public BeamBrandContactConfig $contact,
        #[Title('Product home page'), Description('The product site page that the docs header links back to. Unset: the site root.'), ConfigKey(env: 'BEAM_BRAND_HOME')]
        public ?string $home,
        #[Title('Tagline'), Description('One line saying what the product is, shown in the docs product switcher. Unset: none.'), ConfigKey(env: 'BEAM_BRAND_TAGLINE')]
        public ?string $tagline,
    ) {}
}
