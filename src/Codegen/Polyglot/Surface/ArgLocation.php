<?php

namespace Splicewire\Beam\Codegen\Polyglot\Surface;

/** Where an argument goes on the wire. */
enum ArgLocation: string
{
    case Path = 'path';
    case Query = 'query';
    case QueryFamily = 'queryFamily';
    case Body = 'body';
    case Part = 'part';
}
