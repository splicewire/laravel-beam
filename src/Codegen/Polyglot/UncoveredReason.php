<?php

namespace Splicewire\Beam\Codegen\Polyglot;

/**
 * Every reason {@see SurfaceResolver} stops instead of describing the client. The list is closed: a shape with no
 * case here is described, and a shape with a case is never described in part. Each case has a constructed test in
 * `tests/Codegen/Polyglot/SurfaceResolverRefusalTest.php`.
 *
 * They fall in four groups: inputs the resolver cannot read, shapes contract version 1 leaves out, shapes for which
 * the PHP generator has no defined answer (its output is broken or loses something without saying so), and names
 * that are equal once Go or Rust has cased them.
 */
enum UncoveredReason: string
{
    // Inputs the resolver cannot read.

    /** The options carry `include`, which the PHP stack removed in favour of the `domains` registry. */
    case IncludeOption = 'includeOption';

    /** `domains` is not a map of domain name to a list of `"VERB /path"` keys. */
    case DomainsNotRegistry = 'domainsNotRegistry';

    /** One operation is registered twice, in one domain or in two. */
    case RegisteredTwice = 'registeredTwice';

    /** The registry lists operations the model does not have. The message lists every one. */
    case RegisteredOperationMissing = 'registeredOperationMissing';

    /** A registered operation lacks a `meta` key the polyglot model source writes, or the key does not fit its `params`. */
    case ModelNotPolyglot = 'modelNotPolyglot';

    /** A `methods` override names an operation that is not registered, holds a key other than `name` and `returns`, or changes nothing. */
    case MethodsOverride = 'methodsOverride';

    /** A type reached from a registered operation references a component the model does not have. */
    case DanglingReference = 'danglingReference';

    // Shapes contract version 1 leaves out.

    /** A parameter the spec places in a header or a cookie. */
    case HeaderOrCookieParameter = 'headerOrCookieParameter';

    /** A parameter the spec declares and the model does not carry, or carries without a name. */
    case UnnamedParameter = 'unnamedParameter';

    /** A request media type other than JSON and multipart form data, or a body whose own media type the spec does not list. */
    case RequestMediaType = 'requestMediaType';

    /** The operation streams, or the host had no route to read for it. */
    case Stream = 'stream';

    /** An argument whose type has no wire form where it is sent: a path, a query string or a multipart part. */
    case ArgumentType = 'argumentType';

    /** `collapseBody` on an operation whose body is multipart. */
    case CollapsedMultipart = 'collapsedMultipart';

    // Shapes for which the PHP generator has no defined answer.

    /** The path holds a placeholder no parameter is named for, or one the PHP generator does not read as a placeholder. */
    case PlaceholderWithoutParameter = 'placeholderWithoutParameter';

    /** The spec lists the path parameters in an order other than the path's. */
    case PathOrder = 'pathOrder';

    /** Two parameters of one operation share a name. */
    case ParameterNameTwice = 'parameterNameTwice';

    /** The spec places a parameter in the query that the path interpolates, or in the path one it does not. */
    case LocationDisagrees = 'locationDisagrees';

    /** Two arguments of one request share a name, or are equal once cased. */
    case ArgumentNameTwice = 'argumentNameTwice';

    /** An argument's name is not an identifier. */
    case ArgumentNameNotIdentifier = 'argumentNameNotIdentifier';

    /** An argument would be a property the PHP client's HTTP library declares on its request, and PHP does not rename it there. */
    case ReservedArgumentName = 'reservedArgumentName';

    /** A bracketed query family's name is another argument's name, or two prefixes camel-case to one name. */
    case FamilyNameTaken = 'familyNameTaken';

    /** The `collapseBody` name is a path argument's name. */
    case CollapseNameTaken = 'collapseNameTaken';

    /** A body argument is sent under a wire key the path interpolates; PHP would build the path from the body argument. */
    case BodyWireIsPlaceholder = 'bodyWireIsPlaceholder';

    /** `multipartFile` names a member that is not a body argument. */
    case MultipartFileMissing = 'multipartFileMissing';

    /** A `pathParams`, `parameters` or `bind` entry names no argument of the request. */
    case HintNamesNoArgument = 'hintNamesNoArgument';

    /** A variant gives an argument a name other than the one the primary method gives it. */
    case VariantRenamesArgument = 'variantRenamesArgument';

    /** Two requests of one domain share a request class name; PHP writes one file over the other. */
    case RequestNameTwice = 'requestNameTwice';

    /** A `typed` or `typedAliases` hint on a method PHP has no typed method for. */
    case TypedNameWithoutTypedMethod = 'typedNameWithoutTypedMethod';

    /** A `result` hint the PHP generator rejects: a type other than `array` and `string`, or a malformed `path` or `required`. */
    case ResultType = 'resultType';

    /** A declared refusal whose required members are all generic error keys, so no response could be told apart by them. */
    case GenericRefusal = 'genericRefusal';

    // Names that are equal once Go or Rust has cased them.

    /** Two methods of one service. */
    case MethodNameTwice = 'methodNameTwice';

    /** Two emitted types, records and enums together. */
    case TypeNameTwice = 'typeNameTwice';

    /** Two fields of one emitted record, or a field with no letter or digit to name it by. */
    case FieldNameTwice = 'fieldNameTwice';

    /** Two cases of one emitted enum, or a case with no letter or digit to name it by. */
    case EnumCaseTwice = 'enumCaseTwice';

    /** A request's Go input name, `<Domain><Request.name>Input`, is an emitted type's name. */
    case InputNameIsTypeName = 'inputNameIsTypeName';
}
