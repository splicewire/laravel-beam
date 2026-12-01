<?php

namespace Splicewire\Beam\Tests\Fixtures\Config;

use Schemastud\DataSchemas\Attributes\Title;
use Splicewire\Beam\Config\Attributes\ConfigKey;
use Splicewire\Beam\Config\Attributes\ConfigRoot;
use Splicewire\Beam\Config\ConfigSection;
use Splicewire\Beam\Config\ConfigSectionRefusal;
use Splicewire\Beam\Config\Contracts\ChecksOverrides;
use Splicewire\Beam\Enums\ConfigEffect;
use Splicewire\Beam\Enums\ConfigTier;

/**
 * Fixture (config-sections 34): a section whose check says "a needs b". `a` true while `b` is empty is refused
 * `fixture_code` under {@see $pointer} (`/a`; a test misdeclares it to prove an undeclared pointer is a LogicException).
 * Every call is recorded in {@see $calls}, so a test sees the candidate and the tier the store passed. `label` is a
 * neutral key for writes the check does not care about.
 */
#[ConfigRoot(root: 'qchecked', title: 'Checked')]
class CheckedSection extends ConfigSection implements ChecksOverrides
{
    /** @var list<array{candidate: array<array-key, mixed>, tier: ConfigTier}> */
    public static array $calls = [];

    public static string $pointer = '/a';

    public function __construct(
        #[Title('A'), ConfigKey(ceiling: ConfigTier::Tenant, effect: ConfigEffect::Live)]
        public bool $a,
        #[Title('B'), ConfigKey(ceiling: ConfigTier::Tenant, effect: ConfigEffect::Live)]
        public array $b,
        #[Title('Label'), ConfigKey(ceiling: ConfigTier::Tenant, effect: ConfigEffect::Live)]
        public string $label,
    ) {}

    public static function checkOverride(array $candidate, ConfigTier $tier): array
    {
        self::$calls[] = ['candidate' => $candidate, 'tier' => $tier];

        return ($candidate['a'] ?? false) === true && ($candidate['b'] ?? []) === []
            ? [new ConfigSectionRefusal(self::$pointer, CheckedFixtureError::FixtureCode)]
            : [];
    }
}
