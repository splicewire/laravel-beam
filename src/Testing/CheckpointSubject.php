<?php

namespace Splicewire\Beam\Testing;

/**
 * The role-keyed sign-in a {@see Checkpoint} returns (browser-journeys 04 R4): which demo role, which user,
 * and a signed, expiring sign-in URL. No password is stored or returned.
 *
 * It crosses no boundary, so it is a plain readonly value, not a particle wire shape. The URL is a bearer
 * credential for that user until it expires: it stays out of output, logs and screenshots (runbook
 * `references/auth.md`). {@see __debugInfo()} keeps it out of `dump()` and failure output.
 */
final readonly class CheckpointSubject
{
    public function __construct(
        public string $role,
        public int|string $userKey,
        public string $signInUrl,
    ) {}

    /** @return array{role: string, userKey: int|string, signInUrl: string} */
    public function __debugInfo(): array
    {
        return ['role' => $this->role, 'userKey' => $this->userKey, 'signInUrl' => '[signed URL withheld]'];
    }
}
