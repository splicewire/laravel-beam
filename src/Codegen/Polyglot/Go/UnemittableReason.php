<?php

namespace Splicewire\Beam\Codegen\Polyglot\Go;

/**
 * Every reason {@see GoClientGenerator} stops instead of writing the client. The list is closed: a surface with no
 * case here is written in full, and a surface with a case is never written in part. Each case has a constructed test
 * in `tests/Codegen/Polyglot/Go/GoClientRefusalTest.php`.
 *
 * These are the shapes the surface can describe and Go, the runtime or `go vet` cannot carry. The shapes the surface
 * itself cannot describe stop earlier, in the resolver, with an
 * {@see \Splicewire\Beam\Codegen\Polyglot\UncoveredReason}.
 */
enum UnemittableReason: string
{
    /** The surface was resolved for a contract version this emitter does not write. */
    case ContractVersion = 'contractVersion';

    /** A domain with no method. Its service would hold a client it never uses. */
    case EmptyService = 'emptyService';

    /** Two items Go would give one name: two types, constants or builders of the package, or two members of one type. */
    case NameTwice = 'nameTwice';

    /** A name the generated client keeps for itself (`Client`, `NewClient`, `Do`), or a method `go vet` holds to a standard signature. */
    case ReservedName = 'reservedName';

    /** A name with no ASCII letter or digit to make an identifier from. */
    case EmptyName = 'emptyName';

    /** A record or an enum that is referred to and that the surface does not declare. A resolved surface has none. */
    case UnknownType = 'unknownType';

    /** A type with no Go form where it is used: `bytes` anywhere, or `file` outside the one file of an upload. */
    case TypeHasNoGoForm = 'typeHasNoGoForm';

    /** A record field whose wire key a struct tag cannot hold the same way on every Go the client builds on. */
    case FieldKey = 'fieldKey';

    /** An argument whose type, or whose unset value, no runtime helper sends from where the argument travels. */
    case ArgumentHasNoHelper = 'argumentHasNoHelper';

    /** A bound constant that is not a value of its argument's type, is not a declared case of its enum, or has no Go literal. */
    case BindValue = 'bindValue';

    /** Two methods of one request that declare different refusals. The request's builder registers one list. */
    case RefusalsDisagree = 'refusalsDisagree';

    /** A refusal declared for something other than an HTTP status from 100 to 599. */
    case RefusalStatus = 'refusalStatus';

    /** A request with an HTTP method the runtime does not send. */
    case Verb = 'verb';

    /** A JSON body with no member to send. */
    case EmptyJsonBody = 'emptyJsonBody';

    /** An enum with no case, or with a case that is not a value of its backing type. */
    case EnumCases = 'enumCases';

    /** A `deny` entry that is not a string, or that matches a file other than one domain's own. */
    case DenyGlob = 'denyGlob';

    /** A `module` option that is not a module path `go.mod` takes. */
    case ModulePath = 'modulePath';
}
