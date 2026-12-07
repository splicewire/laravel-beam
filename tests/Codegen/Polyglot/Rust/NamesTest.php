<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot\Rust;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Splicewire\Beam\Codegen\Polyglot\Rust\Names;
use Splicewire\Beam\Codegen\Polyglot\Rust\Unemittable;
use Splicewire\Beam\Codegen\Polyglot\Rust\UnemittableReason;

/**
 * The Rust identifier for each kind of name: how a name is split into words, and what happens to a word Rust keeps.
 */
final class NamesTest extends TestCase
{
    #[DataProvider('names')]
    public function test_a_name_becomes_its_identifier(string $kind, string $name, string $identifier): void
    {
        $this->assertSame($identifier, Names::{$kind}($name));
    }

    /**
     * @return list<array{string, string, string}>
     */
    public static function names(): array
    {
        return [
            // Words: a capital after a small letter or a digit starts one, and so does the last capital of a run.
            ['module', 'GuestTokens', 'guest_tokens'],
            ['module', 'HTMLBody', 'html_body'],
            ['module', 'v2API', 'v2_api'],
            ['method', 'getHTML5Page', 'get_html5_page'],
            // A digit stays with the word before it.
            ['module', 'OAuth2Clients', 'o_auth2_clients'],
            ['type', 'OAuth2Client', 'OAuth2Client'],
            ['type', 'AugmentationErrorDataCfe0392f', 'AugmentationErrorDataCfe0392f'],
            // Anything that is not an ASCII letter or digit only separates words.
            ['module', 'Section-Revisions', 'section_revisions'],
            ['module', 'tenant broker', 'tenant_broker'],
            ['field', 'filter[name]', 'filter_name'],
            ['field', 'created_at', 'created_at'],
            ['type', 'guest_token', 'GuestToken'],
            ['type', 'HTMLBody', 'HtmlBody'],
            ['variant', 'dark-blue', 'DarkBlue'],
            ['variant', 'a.b/c d', 'ABCD'],
            // An identifier cannot begin with a digit.
            ['field', '2fa', '_2fa'],
            ['type', '2faCode', '_2faCode'],
            ['variant', '15x', '_15x'],
            // A keyword is written raw.
            ['module', 'Match', 'r#match'],
            ['method', 'type', 'r#type'],
            ['field', 'fn', 'r#fn'],
            ['positional', 'type', 'r#type'],
            // Three keywords cannot be raw, so they take an underscore.
            ['method', 'self', 'self_'],
            ['field', 'crate', 'crate_'],
            ['field', 'super', 'super_'],
            ['positional', 'self', 'self_'],
            // A method may have the name of a method every type has: its `impl` says so to Clippy.
            ['method', 'new', 'new'],
            ['method', 'default', 'default'],
            // A positional argument steps aside for the names a method's body binds.
            ['positional', 'found', 'found_'],
            ['positional', 'input', 'input_'],
            ['positional', 'refusal', 'refusal_'],
            ['positional', 'request', 'request_'],
            ['positional', 'response', 'response_'],
            ['positional', 'thingId', 'thing_id'],
            ['field', 'input', 'input'],
            // Every enum has `Unknown` for a value it does not declare, and `Self` is the enum.
            ['variant', 'unknown', 'Unknown_'],
            ['variant', 'UNKNOWN', 'Unknown_'],
            ['variant', 'self', 'Self_'],
            ['variant', 'None', 'None'],
            ['variant', 'two_stem', 'TwoStem'],
        ];
    }

    public function test_the_bare_name_of_a_raw_identifier_is_the_name_of_its_file(): void
    {
        $this->assertSame('match', Names::bare('r#match'));
        $this->assertSame('nodes', Names::bare('nodes'));
    }

    #[DataProvider('taken')]
    public function test_a_type_cannot_take_a_name_every_file_uses(string $name): void
    {
        try {
            Names::type($name, 'type '.$name);
        } catch (Unemittable $refused) {
            $this->assertSame(UnemittableReason::ReservedName, $refused->reason);
            $this->assertSame('type '.$name, $refused->where);

            return;
        }

        $this->fail("[{$name}] was written as a type.");
    }

    /**
     * @return list<array{string}>
     */
    public static function taken(): array
    {
        // The names the generated files write bare, and two that only become one of them.
        return array_map(
            static fn (string $name): array => [$name],
            ['Box', 'Err', 'From', 'None', 'Ok', 'Option', 'Result', 'Self', 'Some', 'String', 'Vec', 'option', 'from'],
        );
    }

    public function test_a_variant_may_have_a_name_a_type_may_not(): void
    {
        // A variant is always written after its enum (`Shade::None`), so it shadows nothing.
        foreach (['None', 'Some', 'Ok', 'Err', 'Option', 'String'] as $case) {
            $this->assertSame($case, Names::variant($case));
        }
    }

    #[DataProvider('kinds')]
    public function test_a_name_with_no_letter_or_digit_is_refused(string $kind): void
    {
        try {
            Names::{$kind}('— ·', 'somewhere');
        } catch (Unemittable $refused) {
            $this->assertSame(UnemittableReason::EmptyName, $refused->reason);
            $this->assertSame('somewhere', $refused->where);
            $this->assertStringContainsString('[— ·]', $refused->getMessage());

            return;
        }

        $this->fail("A name with no letter or digit was written as a {$kind}.");
    }

    /**
     * @return list<array{string}>
     */
    public static function kinds(): array
    {
        return [['module'], ['method'], ['field'], ['positional'], ['type'], ['variant']];
    }

    /**
     * The strict and the reserved keywords of the 2024 edition, from the Rust Reference. `crate`, `self` and `super`
     * are keywords Rust does not allow raw; `Self` cannot be a snake-case name.
     */
    public function test_every_keyword_is_written_raw_or_with_an_underscore(): void
    {
        $raw = [
            'as', 'async', 'await', 'break', 'const', 'continue', 'dyn', 'else', 'enum', 'extern', 'false', 'fn', 'for', 'if',
            'impl', 'in', 'let', 'loop', 'match', 'mod', 'move', 'mut', 'pub', 'ref', 'return', 'static', 'struct', 'trait',
            'true', 'type', 'unsafe', 'use', 'where', 'while',
            'abstract', 'become', 'box', 'do', 'final', 'gen', 'macro', 'override', 'priv', 'try', 'typeof', 'unsized',
            'virtual', 'yield',
        ];

        foreach ($raw as $keyword) {
            $this->assertSame('r#'.$keyword, Names::field($keyword));
            $this->assertSame('r#'.$keyword, Names::method(ucfirst($keyword)));
        }

        foreach (['crate', 'self', 'super'] as $keyword) {
            $this->assertSame($keyword.'_', Names::field($keyword));
            $this->assertSame($keyword.'_', Names::module(ucfirst($keyword)));
        }

        // The weak keywords are identifiers wherever the emitter writes a name.
        foreach (['union', 'raw', 'safe', 'macro_rules'] as $word) {
            $this->assertSame($word, Names::field($word));
        }
    }
}
