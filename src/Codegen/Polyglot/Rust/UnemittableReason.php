<?php

namespace Splicewire\Beam\Codegen\Polyglot\Rust;

/**
 * Every reason {@see RustClientGenerator} stops instead of writing the client. The list is closed: a surface with no
 * case here is written in full, and a surface with a case is never written in part. Each case has a constructed test
 * in `tests/Codegen/Polyglot/Rust/RustClientRefusalTest.php`.
 *
 * These are the shapes the surface can describe and Rust, the runtime or the measured layouts cannot carry. The
 * shapes the surface itself cannot describe stop earlier, in the resolver, with an
 * {@see \Splicewire\Beam\Codegen\Polyglot\UncoveredReason}.
 */
enum UnemittableReason: string
{
    /** The surface was resolved for a contract version this emitter does not write. */
    case ContractVersion = 'contractVersion';

    /** A domain whose module would be `types`, `enums`, `mod` or `runtime`, which the generated module already holds. */
    case ModuleName = 'moduleName';

    /** A domain whose accessor would be a method the runtime's `Client` already has, of its own or from `Clone` and `Debug`. */
    case AccessorName = 'accessorName';

    /** A domain with no method. Its service would hold a client it never uses. */
    case EmptyService = 'emptyService';

    /** Two items of one module that Rust would give one name: two domains, two requests, or a parameter and its request's builder. */
    case NameTwice = 'nameTwice';

    /** A record, enum, service or input named for a type or constructor every Rust file has in scope, such as `Option`. */
    case ReservedName = 'reservedName';

    /** A name with no ASCII letter or digit to make an identifier from. */
    case EmptyName = 'emptyName';

    /** A record or an enum that is referred to and that the surface does not declare. A resolved surface has none. */
    case UnknownType = 'unknownType';

    /** A type with no Rust form where it is used: `bytes` anywhere, or `file` outside the one file of an upload. */
    case TypeHasNoRustForm = 'typeHasNoRustForm';

    /** An argument whose type, or whose unset value, no runtime helper sends from where the argument travels. */
    case ArgumentHasNoHelper = 'argumentHasNoHelper';

    /** A bound constant that is not a value of its argument's type, is not a declared case of its enum, or has no Rust literal. */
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

    /** A `deny` entry that is not a string, or that matches a file other than one domain's own module. */
    case DenyGlob = 'denyGlob';

    /** A `crate` option that is not a package name Cargo takes, or whose library name is a Rust keyword. */
    case CrateName = 'crateName';

    /** A line `rustfmt` would break in a way {@see Layout} has not measured. */
    case Layout = 'layout';
}
