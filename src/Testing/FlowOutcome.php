<?php

namespace Splicewire\Beam\Testing;

/**
 * The browser-test helper's own outcome for a flow in one test (browser-journeys 10, ticket 02 ruling 8),
 * written into {@see FlowResultData}. This is the HELPER's verdict, not the test's pass/fail — the Sweep
 * joins pass/fail from JUnit on (file, test). A flow is entered (the test ran its body), skipped because a
 * `BEAM.md` Deviation covers it, or skipped because its {@see Checkpoint} is not applicable here
 * (structurally absent, browser-journeys 16). A further row kind, `captured`, records that an entered flow's
 * screenshot was taken and from which page URL ({@see FlowScreenshot::capture()}, browser-journeys 35).
 * The record command reads only `entered` and `captured` rows.
 */
enum FlowOutcome: string
{
    case Entered = 'entered';
    case SkippedDeviation = 'skipped-deviation';
    case SkippedAbsent = 'skipped-absent';
    case Captured = 'captured';
}
