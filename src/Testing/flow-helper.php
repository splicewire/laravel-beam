<?php

namespace Splicewire\Beam\Testing;

use Pest\TestSuite;
use PHPUnit\Framework\TestCase;

if (! function_exists('Splicewire\Beam\Testing\flow')) {
    /**
     * Name the flow a shipped browser test proves, through one helper (browser-journeys 10). Called as the
     * first line of the test body, it:
     *  - validates the key grammar and the role against the `beam.flows` declaration;
     *  - requires the host test case to carry one of Laravel's four reset traits;
     *  - writes one {@see FlowResultData} row to the run's gitignored `flow-results.jsonl` and its kept copy
     *    under `storage/framework/testing/browser-runs/`;
     *  - SKIPS the test with the covering `BEAM.md` Deviation's reason when one applies;
     *  - when the declaration names a {@see Checkpoint}: SKIPS as structurally absent if it is not applicable
     *    here, otherwise seeds its chain and, for a role, mints the subject (browser-journeys 16);
     *  - returns the {@see FlowScreenshot}; the test calls `->capture($page)`, which takes the screenshot and
     *    records the page URL (or hands `->name()` to `screenshot(filename:)` itself), and `->signIn()` is the
     *    established subject's signed sign-in URL.
     *
     * `$width` is the fixed viewport width the determinism scheme pins, appended to the screenshot name so a
     * flow's baselines at two widths never collide.
     *
     * (This global lives in a file named to avoid a case-insensitive-filesystem clash with the {@see Flow}
     * class — macOS treats `Flow.php` and `flow.php` as one path.)
     */
    function flow(string $key, ?string $role = null, int $width = 1280): FlowScreenshot
    {
        $test = TestSuite::getInstance()->test;

        assert($test instanceof TestCase);

        return FlowRun::record($test, $key, $role, $width);
    }
}
