<?php

namespace Splicewire\Beam\Tests\Fixtures\Config;

use Splicewire\Beam\Localization\Attributes\Message;
use Splicewire\Beam\Localization\CodedError;
use Splicewire\Beam\Localization\Concerns\IsCodedError;

/** Fixture (config-sections 34): the coded error {@see CheckedSection}'s check refuses with. */
enum CheckedFixtureError: string implements CodedError
{
    use IsCodedError;

    #[Message('Set b before turning a on.')]
    case FixtureCode = 'fixture_code';
}
