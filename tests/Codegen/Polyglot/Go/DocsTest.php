<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot\Go;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Splicewire\Beam\Codegen\Polyglot\Go\Docs;

/**
 * Text from the API's description as the lines of a Go doc comment.
 *
 * The proof command is what shows `gofmt` leaves these lines as they are and `go vet` accepts them. These are the
 * rules, one at a time.
 */
final class DocsTest extends TestCase
{
    /**
     * @param  list<string>  $lines
     */
    #[DataProvider('texts')]
    public function test_a_text_becomes_its_doc_lines(?string $text, array $lines): void
    {
        $this->assertSame($lines, Docs::lines(0, $text));
    }

    /**
     * @return array<string, array{0: string|null, 1: list<string>}>
     */
    public static function texts(): array
    {
        return [
            'no text' => [null, []],
            'an empty text' => ['', []],
            'a text of white space' => ["  \n\t \n", []],
            'one line' => ['One line.', ['// One line.']],
            'two lines' => ["First line\nsecond line.", ['// First line', '// second line.']],
            'two paragraphs' => ["First.\n\nSecond.", ['// First.', '//', '// Second.']],
            'blank lines that run together' => ["\nFirst.\n\n \n\nSecond.\n\n", ['// First.', '//', '// Second.']],
            'line ends of another kind' => ["First.\r\nStill first.\rAnd still.", ['// First.', '// Still first.', '// And still.']],

            // White space is single spaces and line ends. No line is indented, so nothing is a code block or a list.
            'indented lines' => ["Steps:\n    one\n\ttwo", ['// Steps:', '// one', '// two']],
            'a list' => ["Either:\n  - one\n  - two", ['// Either:', '// - one', '// - two']],
            'spaces at the ends of a line' => ['  padded  ', ['// padded']],
            'spaces inside a line' => ['a  b', ['// a  b']],
            'white space of other kinds' => ["no\u{A0}break, em\u{2003}space, tab\there, line\u{2028}separator", ['// no break, em space, tab here, line separator']],
            'a control character' => ["bell\x07and null\0here", ['// bell and null here']],
            'a byte order mark' => ["\u{FEFF}Marked.", ['// Marked.']],
            'bytes that are not UTF-8' => ["Bad \xFF byte.", ['// Bad ? byte.']],

            // A doubled backtick or apostrophe is the curly quote `gofmt` would make of it.
            'doubled quotes' => ["A ``quoted'' word.", ['// A “quoted” word.']],
            'a doubled backtick that closes' => ['The ``name`` of it.', ['// The “name“ of it.']],
            'three backticks' => ['```go', ['// “`go']],
            'four apostrophes' => ["''''", ['// ””']],
            'single quotes' => ["It's `code`.", ["// It's `code`."]],

            // A `# ` heading is one wherever it stands alone.
            'a heading' => ["# Heading\n\nText.", ['// # Heading', '//', '// Text.']],
            'a heading with spaces around its text' => ['#   Spaced   out  ', ['// # Spaced   out']],
            'a heading mark in a longer paragraph' => ["# Not a heading\nbecause of this line.", ['// # Not a heading', '// because of this line.']],
            'a heading mark with no space' => ['#NotAHeading', ['// #NotAHeading']],

            // A line `gofmt` takes for a heading of the old kind is written as the `# ` heading it would make of it.
            'a heading of the old kind' => ["Intro text here.\n\nOverview\n\nMore text.", ['// Intro text here.', '//', '// # Overview', '//', '// More text.']],
            'one with a possessive' => ["Intro.\n\nThe API's shape\n\nMore.", ['// Intro.', '//', "// # The API's shape", '//', '// More.']],
            'one with a full stop inside a word' => ["Intro.\n\nVersion 1.2 notes\n\nMore.", ['// Intro.', '//', '// # Version 1.2 notes', '//', '// More.']],
            'one that ends in a digit' => ["Intro.\n\nStep 2\n\nMore.", ['// Intro.', '//', '// # Step 2', '//', '// More.']],
            'one with only link definitions after it' => ["See [the docs].\n\nOverview\n\n[the docs]: https://example.com/docs", ['// See [the docs].', '//', '// # Overview', '//', '// [the docs]: https://example.com/docs']],
            'a short line that comes first' => ["Overview\n\nMore text.", ['// Overview', '//', '// More text.']],
            'a short line that comes last' => ["Intro.\n\nOverview", ['// Intro.', '//', '// Overview']],
            'a short line that begins small' => ["Intro.\n\noverview\n\nMore.", ['// Intro.', '//', '// overview', '//', '// More.']],
            'a short line that ends a sentence' => ["Intro.\n\nIs this one?\n\nMore.", ['// Intro.', '//', '// Is this one?', '//', '// More.']],
            'a short line with a colon' => ["Intro.\n\nNote: this\n\nMore.", ['// Intro.', '//', '// Note: this', '//', '// More.']],
            'a short line with a contraction' => ["Intro.\n\nDon't stop\n\nMore.", ['// Intro.', '//', "// Don't stop", '//', '// More.']],
            'a short line of two sentences' => ["Intro.\n\nEnd. Start\n\nMore.", ['// Intro.', '//', '// End. Start', '//', '// More.']],
            'a short line of two lines' => ["Intro.\n\nOverview\nOf it\n\nMore.", ['// Intro.', '//', '// Overview', '// Of it', '//', '// More.']],

            // `go vet` reads these two as build constraints wherever a comment has them.
            'a line that begins like a build tag' => ["Uses a tag.\n+build linux\nand more.", ['// Uses a tag.', '// \\+build linux', '// and more.']],
            'a line that begins like a build constraint' => ['go:build ignore', ['// \\go:build ignore']],
            'a line that is only the words' => ["+build\n\ngo:build", ['// \\+build', '//', '// \\go:build']],
            'a longer word' => ['+builder and go:builds', ['// +builder and go:builds']],
            'the words inside a line' => ['Set go:build or +build here.', ['// Set go:build or +build here.']],

            // Link definitions go last: the ones the text uses, then the ones it does not.
            'link definitions' => [
                "See [the guide] and [RFC 9110].\n\n[RFC 9110]: https://www.rfc-editor.org/rfc/rfc9110\n[unused]: https://example.com/unused\n[the guide]: https://example.com/guide",
                ['// See [the guide] and [RFC 9110].', '//', '// [RFC 9110]: https://www.rfc-editor.org/rfc/rfc9110', '// [the guide]: https://example.com/guide', '//', '// [unused]: https://example.com/unused'],
            ],
            'link definitions before the text that uses them' => ["[docs]: https://example.com/docs\n\nRead the [docs].", ['// Read the [docs].', '//', '// [docs]: https://example.com/docs']],
            'link definitions in two places' => ["[a]: https://example.com/a\n\nRead [a] and [b].\n\n[b]: https://example.com/b", ['// Read [a] and [b].', '//', '// [a]: https://example.com/a', '// [b]: https://example.com/b']],
            'a link definition given twice' => ["Read [a].\n\n[a]: https://example.com/1\n[a]: https://example.com/2", ['// Read [a].', '//', '// [a]: https://example.com/1', '//', '// [a]: https://example.com/2']],
            'a label over two lines' => ["Read [the\nguide] first.\n\n[the guide]: https://example.com/guide\n[other]: https://example.com/other", ['// Read [the', '// guide] first.', '//', '// [the guide]: https://example.com/guide', '//', '// [other]: https://example.com/other']],
            'link definitions no text uses' => ["Read on.\n\n[a]: https://example.com/a", ['// Read on.', '//', '// [a]: https://example.com/a']],
            'nothing but link definitions' => ["[a]: https://example.com/a\n[b]: mailto://someone", []],
            'a link definition inside a paragraph' => ["Read this.\n[docs]: https://example.com/docs", ['// Read this.', '// [docs]: https://example.com/docs']],
            'an address of another scheme' => ["See it.\n\n[docs]: gemini://example.com", ['// See it.', '//', '// [docs]: gemini://example.com']],
            'an address with no scheme' => ["See it.\n\n[docs]: example.com/docs", ['// See it.', '//', '// [docs]: example.com/docs']],
        ];
    }

    public function test_every_line_is_indented_by_the_tabs_asked_for(): void
    {
        $this->assertSame(["\t// A.", "\t//", "\t// B."], Docs::lines(1, "A.\n\nB."));
        $this->assertSame(["\t\t// A."], Docs::lines(2, 'A.'));
    }

    /**
     * A method's doc is its own text and then what the emitter says of it, such as the argument a method fixes.
     */
    public function test_each_text_is_a_paragraph_of_one_comment(): void
    {
        $this->assertSame(['// First.', '//', '// Second.'], Docs::lines(0, 'First.', 'Second.'));
        $this->assertSame(['// First.', '//', '// Second.'], Docs::lines(0, null, 'First.', '', 'Second.', null));
        $this->assertSame([], Docs::lines(0, null, ''));
        $this->assertSame([], Docs::lines(0));

        // The texts are read as one comment, as `gofmt` will read them.
        $this->assertSame(['// Intro.', '//', '// # Overview', '//', '// More.'], Docs::lines(0, 'Intro.', 'Overview', 'More.'));
        $this->assertSame(['// Read the [docs].', '//', '// Fixes kind to "a".', '//', '// [docs]: https://example.com/docs'], Docs::lines(0, "Read the [docs].\n\n[docs]: https://example.com/docs", 'Fixes kind to "a".'));
    }

    public function test_a_long_line_keeps_its_length(): void
    {
        $line = rtrim(str_repeat('word ', 80));

        $this->assertSame(['// '.$line], Docs::lines(0, $line));
    }

    public function test_no_line_ends_in_white_space_or_holds_a_tab_after_its_indent(): void
    {
        foreach (self::texts() as $name => [$text]) {
            foreach (Docs::lines(1, $text) as $line) {
                $this->assertMatchesRegularExpression('/^\t\/\/(?: \S(?:.*\S)?)?$/Du', $line, $name);
                $this->assertStringNotContainsString("\t", substr($line, 1), $name);
            }
        }
    }
}
