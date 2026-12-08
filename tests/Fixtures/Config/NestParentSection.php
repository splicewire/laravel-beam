<?php

namespace Splicewire\Beam\Tests\Fixtures\Config;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Splicewire\Beam\Config\Attributes\ConfigRoot;
use Splicewire\Beam\Config\ConfigSection;

/**
 * The PARENT of a nested root pair (config-sections 13): `nest` declares `label` and does NOT describe `inner`, which
 * {@see NestChildSection} owns as the root `nest.inner`. Every key is host/deploy, as the nested-root declaration
 * check requires of a parent.
 */
#[ConfigRoot(root: 'nest', title: 'Nest', description: 'A parent root whose package file also holds a child root.')]
class NestParentSection extends ConfigSection
{
    public function __construct(
        #[Title('Label'), Description('What the nest is called.')]
        public string $label,
    ) {}
}
