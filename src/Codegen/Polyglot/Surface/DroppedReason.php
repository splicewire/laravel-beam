<?php

namespace Splicewire\Beam\Codegen\Polyglot\Surface;

/** Why the PHP client has no argument for a query parameter the spec declares. */
enum DroppedReason: string
{
    /** Its camel-cased name is already an argument of the request (`per_page` beside `perPage`). */
    case NameTaken = 'nameTaken';

    /** Its camel-cased name is not an identifier and it is not a bracketed family member. */
    case NotAnIdentifier = 'notAnIdentifier';
}
