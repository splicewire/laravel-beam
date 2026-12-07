<?php

namespace Splicewire\Beam\Tests\Fixtures\Config;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Splicewire\Beam\Config\Attributes\ConfigKey;
use Splicewire\Beam\Config\Attributes\ConfigRoot;
use Splicewire\Beam\Config\ConfigSection;

/**
 * Fixture (config-sections ticket 13, box 3): the copy defects coverage reports beside a missing description. `untitled`
 * has no #[Title]; `stubbed` and `inner.stubbed` still carry the generator's stub description. `described` and `near`
 * are clean: `near` only starts like the stub.
 */
#[ConfigRoot(root: 'cs13.copy', title: 'Copy fixture', description: 'The section the ticket 13 copy tests plant defects under.')]
class Cs13CopySection extends ConfigSection
{
    public function __construct(
        #[Description('A key that has a description but no title.')]
        #[ConfigKey]
        public string $untitled,
        #[Title('Stubbed'), Description('The `stubbed` setting.')]
        #[ConfigKey]
        public string $stubbed,
        #[Title('Described'), Description('A key with its own title and description.')]
        #[ConfigKey]
        public string $described,
        #[Title('Near'), Description('The `near` setting, in seconds, which only starts like the stub.')]
        #[ConfigKey]
        public string $near,
        #[Title('Inner'), Description('A nested group whose own key still carries the stub.')]
        public Cs13CopyInner $inner,
    ) {}
}
