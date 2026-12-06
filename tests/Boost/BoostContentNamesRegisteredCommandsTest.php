<?php

namespace Splicewire\Beam\Tests\Boost;

use Illuminate\Support\Facades\Artisan;
use Splicewire\Beam\Tests\TestCase;

/**
 * laravel-ai-stack ticket 07: Beam's Boost guideline and skills. Boost copies `resources/boost/guidelines/*.md` into a
 * host's agent file and installs `resources/boost/skills/<name>/SKILL.md`, so a command named there that the host
 * does not register sends an agent to a command that does not exist. This reads the shipped files and holds every
 * `php artisan <command>` they name to the commands this package registers.
 */
class BoostContentNamesRegisteredCommandsTest extends TestCase
{
    /** The five generators the guideline must name, each with its check. */
    private const GENERATORS = [
        'splicewire:beam:make:particle-resource',
        'splicewire:beam:make:particle-op',
        'splicewire:beam:make:particle-backing',
        'splicewire:beam:make:particle-relative',
        'splicewire:beam:make:workflow',
    ];

    private static function boostRoot(): string
    {
        return dirname(__DIR__, 2).'/resources/boost';
    }

    /** @return list<string> */
    private static function guidelines(): array
    {
        return glob(self::boostRoot().'/guidelines/*.md') ?: [];
    }

    /** @return list<string> */
    private static function skills(): array
    {
        return glob(self::boostRoot().'/skills/*/SKILL.md') ?: [];
    }

    /** @return list<string> */
    private static function namedCommands(string $text): array
    {
        preg_match_all('/php artisan ([a-z][a-z0-9:-]*)/', $text, $matches);

        return array_values(array_unique($matches[1]));
    }

    public function test_the_package_ships_one_guideline_and_its_skills(): void
    {
        $this->assertCount(1, self::guidelines());
        $this->assertNotEmpty(self::skills());
    }

    public function test_every_command_the_boost_content_names_is_registered(): void
    {
        $registered = array_keys(Artisan::all());

        foreach ([...self::guidelines(), ...self::skills()] as $file) {
            $named = self::namedCommands((string) file_get_contents($file));
            $this->assertNotEmpty($named, basename(dirname($file)).'/'.basename($file).' names no command');

            foreach ($named as $command) {
                $this->assertContains($command, $registered, "{$file} names `php artisan {$command}`, which is not registered");
            }
        }
    }

    public function test_the_guideline_names_the_three_sites_and_the_five_generators(): void
    {
        $guideline = (string) file_get_contents(self::guidelines()[0]);

        foreach (['#[ParticleResource]', '#[ParticleOp]', '#[ResponseFromData]'] as $site) {
            $this->assertStringContainsString($site, $guideline);
        }

        $named = self::namedCommands($guideline);
        foreach (self::GENERATORS as $generator) {
            $this->assertContains($generator, $named, "the guideline does not name {$generator}");
        }

        $this->assertContains('splicewire:beam:doctor', $named, 'the guideline does not name the doctor');
    }

    public function test_every_skill_declares_its_folder_name_and_a_description(): void
    {
        foreach (self::skills() as $file) {
            $this->assertMatchesRegularExpression('/\A---\n(.*?)\n---\n/s', (string) file_get_contents($file), "{$file} has no frontmatter");
            preg_match('/\A---\n(.*?)\n---\n/s', (string) file_get_contents($file), $front);

            $this->assertMatchesRegularExpression('/^name: '.preg_quote(basename(dirname($file)), '/').'$/m', $front[1], "{$file}: name must match its folder");
            $this->assertMatchesRegularExpression('/^description: \S.*$/m', $front[1], "{$file}: description is empty");
        }
    }
}
