<?php

namespace Splicewire\Beam\Tests\Fixtures\Config;

use Illuminate\Support\ServiceProvider;

/** Fixture (config-sections ticket 13): reads the live `cs13.gate.enabled` during boot, the defect the gate fails on. */
class Cs13GateBootReadProvider extends ServiceProvider
{
    public static ?bool $held = null;

    public function boot(): void
    {
        static::$held = (bool) config('cs13.gate.enabled');
    }
}
