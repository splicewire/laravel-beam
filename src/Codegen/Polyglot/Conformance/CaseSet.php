<?php

namespace Splicewire\Beam\Codegen\Polyglot\Conformance;

/** The cases of one domain, in method order, and the methods that have none. It is one corpus file. */
final readonly class CaseSet
{
    /**
     * @param  list<WireCase>  $cases
     * @param  list<Uncased>  $uncased
     */
    public function __construct(
        public string $domain,
        public array $cases,
        public array $uncased,
    ) {}
}
