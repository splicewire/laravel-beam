<?php

namespace Splicewire\Beam\Tests\Fixtures\Testing;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\TestCase;

/**
 * A plain PHPUnit test case (not a Pest test) that a host's flow() call can be recorded for. FlowHelperTest
 * builds one directly; the file is not named *Test.php, so the suite never collects it as a test.
 */
final class PlainPhpunitFlowCase extends TestCase
{
    use RefreshDatabase;

    public function test_records_a_flow(): void
    {
        $this->addToAssertionCount(1);
    }
}
