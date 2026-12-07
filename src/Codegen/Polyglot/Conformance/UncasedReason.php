<?php

namespace Splicewire\Beam\Codegen\Polyglot\Conformance;

/**
 * Every reason {@see CaseSynthesiser} writes no case for a method. The list is closed, and the corpus names each
 * method it leaves out with its reason, so a method without a case is never a method nobody looked at. Each case has
 * a constructed test in `tests/Codegen/Polyglot/Conformance/CaseSynthesiserTest.php`.
 */
enum UncasedReason: string
{
    /** A path argument that is not a string, a UUID, an integer or an enum. */
    case PathArgumentType = 'pathArgumentType';

    /** A path argument's enum has no case made only of unreserved characters, so every value would be re-encoded. */
    case PathValueReserved = 'pathValueReserved';

    /** An argument holds a type no value is made up for: bytes, or a file that is not the request's file part. */
    case TypeHasNoValue = 'typeHasNoValue';

    /** A record holds itself through required fields alone, so no finite value has every required field. */
    case RequiredCycle = 'requiredCycle';

    /** A record with no field that can be set. PHP would send `[]` for it where the contract says `{}`. */
    case EmptyRecord = 'emptyRecord';
}
