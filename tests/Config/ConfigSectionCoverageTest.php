<?php

namespace Splicewire\Beam\Tests\Config;

use Rushing\Doctor\Finding;
use Splicewire\Beam\Config\ConfigSectionCoverage;
use Splicewire\Beam\Config\ConfigSectionRegistry;
use Splicewire\Beam\Doctor\ConfigSectionCoverageAudit;
use Splicewire\Beam\Tests\Fixtures\Config\Cs13CopySection;
use Splicewire\Beam\Tests\Fixtures\Config\NestChildSection;
use Splicewire\Beam\Tests\Fixtures\Config\NestParentSection;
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

    /**
     * config-sections 13: `nest` does not describe `inner`, which `nest.inner` owns as a root of its own. Coverage of
     * `nest` leaves that subtree to the child, and an undescribed sibling key is still uncovered.
     */
    public function test_coverage_does_not_report_a_child_root_as_uncovered(): void
    {
        $fixtures = __DIR__.'/../Fixtures/Config';
        config()->set('nest', [...array_merge(require $fixtures.'/package/nest.php', require $fixtures.'/host/nest.php'), 'stray' => 'nobody describes me']);
        $this->app->instance(ConfigSectionRegistry::class, new ConfigSectionRegistry);
        app(ConfigSectionRegistry::class)
            ->section(NestParentSection::class, owner: 'acme/nest', packageFile: realpath($fixtures.'/package/nest.php'))
            ->section(NestChildSection::class, owner: 'acme/nest');

        $details = array_map(static fn (Finding $finding): string => $finding->detail, app(ConfigSectionCoverageAudit::class)->run());
        $uncovered = array_values(array_filter($details, static fn (string $detail): bool => str_contains($detail, 'covered by no section key')));

        $this->assertCount(1, $uncovered, implode("\n", $details));
        $this->assertStringContainsString('nest: 1 key(s) in config() are covered by no section key', $uncovered[0]);
        $this->assertStringContainsString('/stray', $uncovered[0]);
        $this->assertStringNotContainsString('/inner', $uncovered[0]);

        foreach ($details as $detail) {
            $this->assertStringNotContainsString('package defaults in', $detail, 'the parent\'s package defaults validate without the child\'s block');
        }
    }
}
