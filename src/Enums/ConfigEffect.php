<?php

namespace Splicewire\Beam\Enums;

use Schemastud\DataSchemas\Attributes\Title;
use Schemastud\DataSchemas\Contracts\ProvidesEnumLabel;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * When a change to a key takes effect (ADR-0245). `Deploy` is the default for every key: a key is only ever
 * declared `Live` or `Reload` deliberately, because promising a live change that boot already read is the lie
 * the boot-read audit exists to catch.
 */
#[TypeScript, Title('Config effect')]
enum ConfigEffect: string implements ProvidesEnumLabel
{
    /** The next request, job or command reads the new value. */
    case Live = 'live';

    /** Long-lived workers read it once; it applies after they reload. */
    case Reload = 'reload';

    /** Only a deploy (a host file or env change) changes it. */
    case Deploy = 'deploy';

    /** The case's rendered label (launch 291, APP-09b): what a host shows for this option instead of its backing value. */
    public function label(): string
    {
        return match ($this) {
            self::Live => 'Live',
            self::Reload => 'Reload',
            self::Deploy => 'Deploy',
        };
    }
}
