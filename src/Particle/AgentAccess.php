<?php

namespace Splicewire\Beam\Particle;

/**
 * What a resource offers an agent through the generic record tools (ai-maturity-angle 01 Ruling 2, ticket 09).
 *
 * It is the value of `#[ParticleResource(agent: ...)]`, beside `false` (declared not offered) and `null`
 * (undeclared, counted by {@see \Splicewire\Beam\Doctor\UndeclaredAgentOfferAudit}). `Write` includes `Read`.
 *
 * The slot is a declaration, not a grant. Every call is still authorized at call time through the resource's own
 * read guard and write gate, as the actor making it.
 */
enum AgentAccess: string
{
    case Read = 'read';
    case Write = 'write';

    /** Whether this access lets an agent read records. Both cases do. */
    public function reads(): bool
    {
        return true;
    }

    /** Whether this access lets an agent create or update records. */
    public function writes(): bool
    {
        return $this === self::Write;
    }
}
