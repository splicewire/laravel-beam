<?php

namespace Splicewire\Beam\Config;

use Splicewire\Beam\Localization\CodedError;

/**
 * One refusal a {@see Contracts\ChecksOverrides} section returns (config-sections 34): the RFC 6901 pointer of the key it
 * refuses, which the section must declare, and the coded error whose case value is the wire code and whose message is
 * localized. The store answers 422 with `errors` and `codes` keyed by the pointer itself.
 */
final class ConfigSectionRefusal
{
    /**
     * @param  array<string, scalar>  $params  the coded error's message parameters
     */
    public function __construct(
        public string $pointer,
        public CodedError $error,
        public array $params = [],
    ) {}
}
