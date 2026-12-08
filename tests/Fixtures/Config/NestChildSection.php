<?php

namespace Splicewire\Beam\Tests\Fixtures\Config;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Optional;
use Splicewire\Beam\Config\Attributes\ConfigKey;
use Splicewire\Beam\Config\Attributes\ConfigRoot;
use Splicewire\Beam\Config\ConfigSection;
use Splicewire\Beam\Enums\ConfigEffect;
use Splicewire\Beam\Enums\ConfigTier;

/**
 * The CHILD of a nested root pair (config-sections 13): `nest.inner` owns `nest`'s `inner` subtree. Registered with no
 * package file of its own, as `beam.tenancy.synthetic` is: its defaults sit inside the parent's file.
 */
#[ConfigRoot(root: 'nest.inner', title: 'Nest inner', description: 'A child root nested in its parent\'s config.')]
class NestChildSection extends ConfigSection
{
    public function __construct(
        #[Title('Flag'), Description('An operator-overridable switch.')]
        #[ConfigKey(ceiling: ConfigTier::Operator, effect: ConfigEffect::Live)]
        public bool $flag,
        #[Title('Token'), Description('A credential only the child declares secret.'), ConfigKey(secret: true)]
        public string|Optional|null $token,
    ) {}
}
