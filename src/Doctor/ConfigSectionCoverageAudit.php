<?php

namespace Splicewire\Beam\Doctor;

use Rushing\Doctor\DoctorAudit;
use Rushing\Doctor\DoctorStatus;
use Rushing\Doctor\Finding;
use Schemastud\DataSchemas\Migration\AcceptanceGate;
use Splicewire\Beam\Config\ConfigSectionCoverage;
use Splicewire\Beam\Config\ConfigSectionDeclarations;
use Splicewire\Beam\Config\ConfigSectionRegistry;
use Splicewire\Beam\Config\ConfigSectionSchema;
use Splicewire\Beam\Config\Overrides\ConfigOverlay;
use Splicewire\Beam\Config\RegisteredConfigSection;
use Splicewire\Beam\Doctor\Support\ConfigRootCensus;
use Throwable;

/**
 * **Every key under a declared root is described** (config-sections ticket 06), and since ticket 13 the doctor gates
 * on it. For each registered Config Section:
 *
 * - every key in the root's merged values is covered by the section, a nested class or map entry, or a
 *   `#[ConfigOpaque]` key ({@see ConfigSectionCoverage::uncovered()}); an uncovered key is one a Config area cannot
 *   show, type or validate, and an operator write to it is refused for want of a declaration;
 * - the package defaults (the registered package file) validate against the section's schema, so the section and the
 *   file it describes agree;
 * - every key has a title, and a description that is not the generator's harvested draft (`#[ConfigDraft]`) or its stub
 *   ("The `name` setting."), per {@see ConfigSectionCoverage::drafts()};
 * - the section declares nothing the ladder cannot honour ({@see ConfigSectionDeclarations}): no explicit
 *   `secret: false` below a secret, no secret inside a list of records, no secret open to the operator tier without a
 *   `closed:` either way, and no secret the declaration walk cannot reach.
 *
 * The values read are the package and host tiers, without the operator's published layer
 * ({@see ConfigOverlay::base()}).
 *
 * **The gate** (ticket 13's Contract step; root 78a46792). Registered as a gate, so any Fail stops the doctor:
 *
 * - a gated root's finding above is a Fail; a root {@see ConfigRootCensus::exempt()} names (third-party or beam-free,
 *   by owner or by the package that ships the file) reports the same finding as info, and never blocks;
 * - a section that could not be checked on a gated root is a Fail: a gate does not pass what it did not measure;
 * - a beam-ladder root no section declares yet is reported at {@see self::UNDECLARED} (Warn), the migrate work still
 *   owed, and does not block;
 * - a census that cannot be taken is a Warn, and every declared root is then gated, since nothing is known exempt.
 */
class ConfigSectionCoverageAudit implements DoctorAudit
{
    public const CHECK = 'config.section-coverage';

    /** How an undeclared beam-ladder root reports. Warn, not Fail, until migrate finishes (root 78a46792). */
    public const UNDECLARED = DoctorStatus::Warn;

    /** The prefix an exempt root's finding carries, reported as info (Pass) so it never blocks. */
    public const EXEMPT = 'info, exempt from the gate (%s root): ';

    private const SHOWN = 5;

    public function __construct(
        protected ConfigSectionRegistry $sections,
    ) {}

    /** @return list<Finding> */
    public function run(): array
    {
        $findings = [];
        $sections = $this->sections->all();

        // The census is taken once: it decides which declared roots are exempt, and it is reported below.
        try {
            $census = $this->census();
            $roots = $census->roots();
            $censusError = null;
        } catch (Throwable $e) {
            $census = null;
            $roots = [];
            $censusError = $e->getMessage();
        }

        foreach ($sections as $registered) {
            $entry = $roots[$registered->root()] ?? null;
            $exemptAs = $entry !== null && ConfigRootCensus::exempt($entry) ? $this->exemptFamily($entry) : null;

            array_push($findings, ...$this->section($registered, $exemptAs));
        }

        $gated = array_filter($findings, static fn (Finding $finding): bool => $finding->status !== DoctorStatus::Pass);

        if ($sections !== [] && $gated === []) {
            array_unshift($findings, Finding::pass(self::CHECK, sprintf('%d Config Section(s): on every gated root, every merged key is covered, the package defaults validate, and every key has a title and a description.', count($sections))));
        }

        array_push($findings, ...$this->ownership($census, $roots, $censusError));

        return $findings;
    }

    /**
     * The config-root ownership census: one info finding (the roots by family, the unowned-by-design and the exempt
     * declared roots by name), plus one {@see self::UNDECLARED} finding listing the beam-ladder roots no section
     * declares yet. A census that could not be taken is one Warn instead.
     *
     * @param  array<string, array{root: string, owner: string, source: string, family: string, declared: bool, shippedBy: ?string, shippedFamily: ?string}>  $roots
     * @return list<Finding>
     */
    protected function ownership(?ConfigRootCensus $census, array $roots, ?string $censusError): array
    {
        if ($census === null) {
            // A census that could not be taken or classified is INDETERMINATE, not a pass: a status-based consumer must
            // not read a failed census as a valid empty skip-set (LANE-B-2370 MEDIUM).
            return [Finding::warn(self::CHECK, sprintf('Config root ownership census not taken, so no declared root is exempt: %s', $censusError))];
        }

        $families = array_count_values(array_map(static fn (array $entry): string => $entry['family'], $roots));
        $breakdown = implode(', ', array_map(
            static fn (string $family, int $count): string => "{$count} {$family}",
            array_keys($families),
            array_values($families),
        ));

        $unowned = $census->unownedByDesign();
        $exempt = array_filter($roots, static fn (array $entry): bool => $entry['declared'] && ConfigRootCensus::exempt($entry));

        $findings = [Finding::pass(self::CHECK, sprintf(
            'Config root ownership (info): %d root(s)%s. Owner source: the registry for a declared root, the config/ file tree otherwise; family from the owning package declared requires. Unowned by design (no Config Section expected): %s. Declared but exempt from the gate: %s.',
            count($roots),
            $breakdown === '' ? '' : ' — '.$breakdown,
            $this->named($unowned),
            $this->named($exempt),
        ))];

        $undeclared = $census->undeclaredOnLadder();

        if ($undeclared !== []) {
            $findings[] = new Finding(self::UNDECLARED, self::CHECK, sprintf(
                'Config root ownership: %d beam-ladder root(s) have no Config Section yet: %s.',
                count($undeclared),
                $this->named($undeclared),
            ));
        }

        return $findings;
    }

    /** The census, as a seam so a test can substitute one that throws and assert the indeterminate path. */
    protected function census(): ConfigRootCensus
    {
        return new ConfigRootCensus($this->sections);
    }

    /**
     * One section's findings. On a gated root (`$exemptAs` null) every defect is a Fail; on an exempt root it is info.
     *
     * @return list<Finding>
     */
    protected function section(RegisteredConfigSection $registered, ?string $exemptAs = null): array
    {
        $root = $registered->root();
        $findings = [];

        try {
            $values = app(ConfigOverlay::class)->base($root);
            $uncovered = ConfigSectionCoverage::uncovered($registered->section, is_array($values) ? $values : []);

            if ($uncovered !== []) {
                $findings[] = $this->defect($exemptAs, sprintf(
                    '%s: %d key(s) in config() are covered by no section key and no #[ConfigOpaque]: %s',
                    $root,
                    count($uncovered),
                    $this->listed($uncovered),
                ));
            }

            $defaults = $this->packageDefaults($registered);

            if ($defaults !== null && ! app(AcceptanceGate::class)->accepts($defaults, app(ConfigSectionSchema::class)->for($registered->section))) {
                $findings[] = $this->defect($exemptAs, sprintf(
                    '%s: the package defaults in %s do not validate against %s, so the section misdescribes its own file.',
                    $root,
                    $registered->packageFile,
                    $registered->section,
                ));
            }

            $drafts = ConfigSectionCoverage::drafts($registered->section);

            if ($drafts !== []) {
                $findings[] = $this->defect($exemptAs, sprintf(
                    '%s: %d key(s) have no description, or still the harvested draft (#[ConfigDraft] or the stub "The `name` setting."), or no title: %s',
                    $root,
                    count($drafts),
                    $this->listed($drafts),
                ));
            }

            // config-sections 22, 21, 17: what the section DECLARES that the ladder cannot honour, or honours silently.
            // config-sections 13: with the roots registered below this one, the nested-root declaration check too.
            foreach (ConfigSectionDeclarations::findings($registered->section, $this->sections->rootsBelow($root)) as $finding) {
                $findings[] = $this->defect($exemptAs, "{$root}: {$finding['message']}");
            }
        } catch (Throwable $e) {
            $findings[] = $this->defect($exemptAs, sprintf('%s: the section could not be checked: %s', $root, $e->getMessage()));
        }

        return $findings;
    }

    /** A defect: a Fail on a gated root, info (Pass, prefixed) on an exempt one. */
    private function defect(?string $exemptAs, string $detail): Finding
    {
        return $exemptAs === null
            ? Finding::fail(self::CHECK, $detail)
            : Finding::pass(self::CHECK, sprintf(self::EXEMPT, $exemptAs).$detail);
    }

    /**
     * The family that makes a census entry exempt: the owner's, or else the shipping package's.
     *
     * @param  array{family: string, shippedFamily?: ?string}  $entry
     */
    private function exemptFamily(array $entry): string
    {
        return in_array($entry['family'], ConfigRootCensus::EXEMPT_FAMILIES, true) ? $entry['family'] : (string) $entry['shippedFamily'];
    }

    /** @param array<string, array{root: string, owner: string, source: string, family: string, shippedBy?: ?string}> $entries */
    private function named(array $entries): string
    {
        return $entries === []
            ? 'none'
            : implode('; ', array_map(static fn (array $e): string => sprintf(
                '%s (package %s, family %s, by %s%s)',
                $e['root'],
                $e['owner'],
                $e['family'],
                $e['source'],
                ($e['shippedBy'] ?? null) !== null ? ", shipped by {$e['shippedBy']}" : '',
            ), array_values($entries)));
    }

    /** @return array<array-key, mixed>|null */
    protected function packageDefaults(RegisteredConfigSection $registered): ?array
    {
        if ($registered->packageFile === null || ! is_file($registered->packageFile)) {
            return null;
        }

        $values = (static fn (string $path): mixed => require $path)($registered->packageFile);

        // A root registered below this one owns its subtree of the file (config-sections 13): validated by its own
        // section, never against this one's schema.
        $values = $this->sections->withoutRootsBelow($registered->root(), $values);

        return is_array($values) ? $values : null;
    }

    /** @param list<string> $pointers */
    private function listed(array $pointers): string
    {
        $shown = implode(', ', array_slice($pointers, 0, self::SHOWN));

        return count($pointers) > self::SHOWN ? $shown.sprintf(' (+%d more)', count($pointers) - self::SHOWN) : $shown;
    }
}
