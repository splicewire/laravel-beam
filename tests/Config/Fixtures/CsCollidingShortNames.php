<?php

// Two Data classes that share one SHORT NAME (CsCollideShared) in two different namespaces, both reachable from one
// config section. The generator keys an ordinary (non-SchemaIdentity) nested class's `$def` by its short name, so BOTH
// resolve to the single `#/$defs/CsCollideShared` — the collision the W5 U1 R2 fix must resolve without guessing.
// Declared in brace-namespace blocks (a single-line `namespace` file cannot hold two namespaces) and required from the
// test file; the test itself stays in ConfigSectionNestedMapTest.

namespace Splicewire\Beam\Tests\Config\CollideMap {
    use Schemastud\DataSchemas\Attributes\MapValues;
    use Splicewire\Beam\Data\BeamData;

    /** The map variant: `m` is a `#[MapValues]` map, so in its own right its empty default [] should be admitted. */
    class CsCollideShared extends BeamData
    {
        /** @param  array<string, string>  $m */
        public function __construct(
            #[MapValues('string')]
            public array $m,
        ) {}
    }
}

namespace Splicewire\Beam\Tests\Config\CollideScalar {
    use Splicewire\Beam\Data\BeamData;

    /** The scalar variant: `m` is a plain string. It shares the map variant's short-name def but is NOT a map. */
    class CsCollideShared extends BeamData
    {
        public function __construct(
            public string $m,
        ) {}
    }
}
