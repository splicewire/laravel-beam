<?php

namespace Splicewire\Beam\Tests\Config;

use Splicewire\Beam\Config\ConfigSectionCoverage;
use Splicewire\Beam\Tests\Fixtures\Config\Cs13CopySection;
use Splicewire\Beam\Tests\TestCase;

/**
 * Box 3 of config-sections ticket 13: {@see ConfigSectionCoverage::drafts()} reports a key with no #[Title] (test c) and
 * a key whose description is still the generator's stub, "The `x` setting." (test d), beside the missing description
 * and the #[ConfigDraft] it already reported. Planted on {@see Cs13CopySection}.
 */
class ConfigSectionCoverageTest extends TestCase
{
    public function test_a_key_with_no_title_is_reported(): void
    {
        $this->assertContains('/untitled', ConfigSectionCoverage::drafts(Cs13CopySection::class));
    }

    public function test_a_key_whose_description_is_the_generator_stub_is_reported_at_any_depth(): void
    {
        $drafts = ConfigSectionCoverage::drafts(Cs13CopySection::class);

        $this->assertContains('/stubbed', $drafts);
        $this->assertContains('/inner/stubbed', $drafts);
    }

    public function test_only_the_planted_keys_are_reported(): void
    {
        // `described` is clean, and so is `near`, whose description only starts like the stub.
        $this->assertSame(['/untitled', '/stubbed', '/inner/stubbed'], ConfigSectionCoverage::drafts(Cs13CopySection::class));
    }
}
