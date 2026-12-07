<?php

namespace Splicewire\Beam\Codegen\Polyglot\Surface;

/**
 * Every kind a {@see SurfaceType} can be. The first eight are the model's primitives; `file` is a multipart file
 * part; `record` and `enum` name an emitted type. A union, an intersection, an external type and an unnamed record
 * are all `json` (contract section 5).
 */
enum TypeKind: string
{
    case String = 'string';
    case Uuid = 'uuid';
    case Int = 'int';
    case Float = 'float';
    case Bool = 'bool';
    case Timestamp = 'timestamp';
    case Bytes = 'bytes';
    case Json = 'json';
    case File = 'file';
    case ListOf = 'list';
    case MapOf = 'map';
    case Optional = 'optional';
    case Record = 'record';
    case Enum = 'enum';

    /** A kind sent as one string, number or boolean. */
    public function isScalar(): bool
    {
        return in_array($this, [self::String, self::Uuid, self::Int, self::Float, self::Bool, self::Enum], true);
    }
}
