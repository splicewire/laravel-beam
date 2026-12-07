<?php

namespace Splicewire\Beam\Codegen\Polyglot\Surface;

/** How a request carries its body (contract sections 2 and 4). */
enum BodyKind: string
{
    case None = 'none';
    case Json = 'json';
    case Collapsed = 'collapsed';
    case Multipart = 'multipart';
}
