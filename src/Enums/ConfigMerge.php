<?php

namespace Splicewire\Beam\Enums;

use Schemastud\DataSchemas\Attributes\Title;
use Schemastud\DataSchemas\Contracts\ProvidesEnumLabel;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * How an override combines with the value it covers (ADR-0245). Declared per key; inert until an override tier
 * exists, and recorded now so a section's declaration does not change when one does.
 */
#[TypeScript, Title('Config merge')]
enum ConfigMerge: string implements ProvidesEnumLabel
{
    /** The override replaces the value below it. */
    case Replace = 'replace';

    /** Maps merge recursively; the override wins key by key. */
    case Deep = 'deep';

    /** The override may add map entries but never replaces the package's own (a model catalog). */
    case Extend = 'extend';

    /** The case's rendered label (launch 291, APP-09b): what a host shows for this option instead of its backing value. */
    public function label(): string
    {
        return match ($this) {
            self::Replace => 'Replace',
            self::Deep => 'Deep',
            self::Extend => 'Extend',
        };
    }
}
