<?php

namespace Splicewire\Beam\Particle\Backing;

enum ParticleOwnershipMode: string
{
    case Actor = 'actor';

    case Workspace = 'workspace';

    case Central = 'central';
}
