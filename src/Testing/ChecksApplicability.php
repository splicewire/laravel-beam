<?php

namespace Splicewire\Beam\Testing;

/**
 * An optional addition to {@see Checkpoint}, for a checkpoint whose applicability rests on a host fact that
 * ticket 04 R7's three facts cannot see (browser-journeys 16, a disclosed deviation from R7).
 *
 * R7 makes a checkpoint applicable when its classes exist, its registered seed-step gates are truthy, and its
 * parent applies. That proved too weak for beam-accounts' demo team at the flagship: the flagship turns the
 * demo-users seed gate ON for every Browser run (ticket 29) while declaring the teams estate absent, so the
 * gate alone called the checkpoint applicable on a host whose account pages are not served. A checkpoint
 * that implements this reads an already-declared fact (a config declaration, never a database query) and
 * names it.
 *
 * {@see CheckpointEstablisher} asks after R7's three facts, so the result is the same structural-absence skip.
 */
interface ChecksApplicability
{
    /**
     * Null when this host can hold the state. Otherwise what is missing, phrased to follow "needs", e.g.
     * `the teams estate (beam.accounts.register_migrations is 'absent')`.
     */
    public function absentBecause(): ?string;
}
