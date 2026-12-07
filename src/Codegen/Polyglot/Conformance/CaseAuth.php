<?php

namespace Splicewire\Beam\Codegen\Polyglot\Conformance;

/** How the client that sends a case is built (contract section 9). */
enum CaseAuth: string
{
    /** A client holding {@see Corpus::TOKEN}. */
    case Bearer = 'bearer';

    /** A guest client holding {@see Corpus::GUEST_TOKEN}. */
    case Guest = 'guest';

    /** A client with no token. */
    case None = 'none';
}
