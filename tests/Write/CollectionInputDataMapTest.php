<?php

namespace Splicewire\Beam\Tests\Write;

use Splicewire\Beam\Collections\CollectionInputData;
use Splicewire\Beam\Tests\TestCase;
use Splicewire\Beam\Write\Contracts\MapsToModelAttributes;
use Splicewire\Beam\Write\ModelAttributeMapper;

/**
 * particle-write-surface 10: the `records` resource's `input:` declares its column map through the interface,
 * not the duck type, so {@see ModelAttributeMapper::map()} answers it on the declared branch.
 */
class CollectionInputDataMapTest extends TestCase
{
    public function test_the_collection_input_declares_its_map_and_writes_its_fields_verbatim(): void
    {
        $input = new CollectionInputData(['title' => 'First', 'publishedAt' => null]);

        $this->assertInstanceOf(MapsToModelAttributes::class, $input);
        $this->assertSame(['title' => 'First', 'publishedAt' => null], ModelAttributeMapper::map($input));
    }
}
