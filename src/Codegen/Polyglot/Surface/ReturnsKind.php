<?php

namespace Splicewire\Beam\Codegen\Polyglot\Surface;

/** What a method returns for a 2xx response (contract section 6). */
enum ReturnsKind: string
{
    case Raw = 'raw';
    case Record = 'record';
    case RecordList = 'recordList';
    case Json = 'json';
    case String = 'string';
}
