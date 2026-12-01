<?php

namespace Splicewire\Beam\Tests\Fixtures\Config;

use Illuminate\Support\ServiceProvider;

/** Fixture (config-sections ticket 13): reads only the deploy key `cs13.gate.label` during boot, which the gate passes. */
class Cs13GateCleanProvider extends ServiceProvider
{
    public static ?string $label = null;

    public function boot(): void
    {
        static::$label = (string) config('cs13.gate.label');
    }
}
