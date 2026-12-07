<?php

namespace Splicewire\Beam\Codegen\Polyglot\Conformance;

/** Which case of a method this is. The value is the last part of the case's id. */
enum CaseKind: string
{
    /** The required arguments alone, as a bearer client. Every method that has cases has this one. */
    case Minimal = 'minimal';

    /** Every argument, as a bearer client. Written when it differs from the minimal case. */
    case Full = 'full';

    /** The minimal case again as a guest client. The first method of each domain has it. */
    case Guest = 'guest';

    /** The minimal case again as a client with no token. The first method of each domain has it. */
    case Anonymous = 'anonymous';

    public function auth(): CaseAuth
    {
        return match ($this) {
            self::Minimal, self::Full => CaseAuth::Bearer,
            self::Guest => CaseAuth::Guest,
            self::Anonymous => CaseAuth::None,
        };
    }
}
