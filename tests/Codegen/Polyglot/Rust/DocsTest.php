<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot\Rust;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Splicewire\Beam\Codegen\Polyglot\Rust\Docs;

/**
 * A description as a Rust doc comment: what it says is kept, and what `rustdoc` would have made of it is not.
 *
 * That `rustdoc` and Clippy accept these lines is the proof command's to say (`composer polyglot:rust-client` builds
 * the docs with warnings denied, and has `rustdoc` find no test in the generated module). These are the rules, one at
 * a time. `assert!(false);` stands for any line of a description that must never be run.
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
     * @return array<string, array{string|null, list<string>}>
     */
    public static function texts(): array
    {
        return [
            'no text' => [null, []],
            'an empty text' => ['', []],
            'a text of blank lines' => ["\n\n  \n", []],
            'one line' => ['One line.', ['/// One line.']],
            'a blank line between paragraphs has no trailing space' => ["First.\n\nSecond.", ['/// First.', '///', '/// Second.']],
            'blank lines around the text are dropped and line ends are trimmed' => ["\n\nFirst.   \r\nSecond.\t\n\n", ['/// First.', '/// Second.']],
            'four columns of indent would be a code block, so three are kept' => ['     five in', ['///    five in']],
            'a tab is four columns' => ["\tTabbed\tinside", ['///    Tabbed    inside']],
            'a nested list keeps the indent it can' => ["- a\n  - b", ['/// - a', '///   - b']],

            'a bracket would be a link to an item' => ['A [link] here', ['/// A \\[link\\] here']],
            'an angle bracket would be HTML' => ['A <b> tag and a > b', ['/// A \\<b> tag and a > b']],
            'a backslash would escape what follows it' => ['back\\slash', ['/// back\\\\slash']],
            'nothing in a code span is escaped' => ['a `[x] <y> \\z` b', ['/// a `[x] <y> \\z` b']],
            'a code span of two backticks holds one' => ['a ``b ` c`` d', ['/// a ``b ` c`` d']],
            'a backtick with no partner is escaped, and so is what follows it' => ['an `unpaired [tick]', ['/// an \\`unpaired \\[tick\\]']],

            'a bare URL becomes a link' => ['See https://a.test/x for more', ['/// See <https://a.test/x> for more']],
            'what ends the sentence is not part of the address' => ['See https://a.test/x. Or http://b.test/y?z=1!', ['/// See <https://a.test/x>. Or <http://b.test/y?z=1>!']],
            'a bracket around a URL is not part of it' => ['(see https://a.test/x).', ['/// (see <https://a.test/x>).']],
            'a bracket inside a URL is' => ['(see https://a.test/x_(y)).', ['/// (see <https://a.test/x_(y)>).']],
            'a link the author wrote in angle brackets is kept' => ['kept <https://a.test/x>.', ['/// kept <https://a.test/x>.']],
            'a link the author wrote as Markdown is kept' => ['the [query builder docs](https://a.test/docs/v5).', ['/// the [query builder docs](https://a.test/docs/v5).']],
            'the words of a kept link are still escaped' => ['[a <b> c](https://a.test/p)', ['/// [a \\<b> c](https://a.test/p)']],
            'a Markdown link to anything but an http address is text' => ['[here](./local.md)', ['/// \\[here\\](./local.md)']],
            'a scheme with nothing after it is text' => ['https:// alone', ['/// https:// alone']],

            'a fence is marked as text, whatever language it named' => ["```php\n\$a = [1];\n```", ['/// ```text', '/// $a = [1];', '/// ```']],
            'nothing inside a fence is escaped' => ["```\n<a> [b] \\c `d\n```", ['/// ```text', '/// <a> [b] \\c `d', '/// ```']],
            'a tilde fence is one too' => ["~~~json\n{}\n~~~", ['/// ~~~text', '/// {}', '/// ~~~']],
            'a fence the text never closes is closed' => ["```\nopen only", ['/// ```text', '/// open only', '/// ```']],
            'a longer closing fence closes' => ["```\na\n`````\nafter [x]", ['/// ```text', '/// a', '/// ```', '/// after \\[x\\]']],
            'a line of three backticks with a backtick after them is a code span' => ['```a``` and [b]', ['/// ```a``` and \\[b\\]']],

            'a tilde fence in a block quote is written at the margin, as text' => ["> ~~~rust\n> assert!(false);\n> ~~~", ['/// ~~~text', '/// assert!(false);', '/// ~~~']],
            'a backtick fence in a block quote is too' => ["> ```rust\n> assert!(false);\n> ```", ['/// ```text', '/// assert!(false);', '/// ```']],
            'a block quote needs no space after its marker' => [">```\n>assert!(false);\n>```", ['/// ```text', '/// assert!(false);', '/// ```']],
            'a backtick fence in a list item' => ["- ```rust\n  assert!(false);\n  ```", ['/// ```text', '/// assert!(false);', '/// ```']],
            'a tilde fence in a list item' => ["* ~~~\n  assert!(false);\n  ~~~", ['/// ~~~text', '/// assert!(false);', '/// ~~~']],
            'a backtick fence in a numbered item' => ["1. ```rust\n   assert!(false);\n   ```", ['/// ```text', '/// assert!(false);', '/// ```']],
            'a tilde fence in a numbered item' => ["2) ~~~rust\n   assert!(false);\n   ~~~", ['/// ~~~text', '/// assert!(false);', '/// ~~~']],
            'a fence in a list item in a block quote' => ["> - ```rust\n>   assert!(false);\n>   ```", ['/// ```text', '/// assert!(false);', '/// ```']],
            'a fence in a block quote in a list item' => ["+ > ~~~\n  > assert!(false);\n  > ~~~", ['/// ~~~text', '/// assert!(false);', '/// ~~~']],
            'the text around a quoted fence stays in the quote' => ["> Before [x].\n> ```rust\n> assert!(false);\n> ```\n> After.", ['/// > Before \\[x\\].', '/// ```text', '/// assert!(false);', '/// ```', '/// > After.']],
            'a fence in a container keeps the indent of its own lines' => ["> ~~~\n>     deep\n> ~~~\n- ```\n      deep\n  ```", ['/// ~~~text', '///     deep', '/// ~~~', '/// ```text', '///     deep', '/// ```']],
            'a fence its block quote never closes ends where the quote does' => ["> ```rust\n> assert!(false);\nafter [x]", ['/// ```text', '/// assert!(false);', '/// ```', '/// after \\[x\\]']],
            'a fence its list item never closes ends where the item does' => ["- ~~~rust\n  assert!(false);\n- next", ['/// ~~~text', '/// assert!(false);', '/// ~~~', '/// - next']],
            'a blank line is inside the list item' => ["- ```\n  a\n\n  b\n  ```", ['/// ```text', '/// a', '///', '/// b', '/// ```']],
            'a fence that follows the one a container ended is marked too' => ["- ```rust\n  assert!(false);\n```rust\nassert!(false);\n```", ['/// ```text', '/// assert!(false);', '/// ```', '/// ```text', '/// assert!(false);', '/// ```']],
            'five columns after a block quote marker would be a code block, so four are kept' => ['>     assert!(false);', ['/// >    assert!(false);']],
            'and four after a list marker' => ["-     assert!(false);\n10.      assert!(false);", ['/// -    assert!(false);', '/// 10.    assert!(false);']],
            'and after each marker of a nested one' => ['> -      assert!(false);', ['/// > -    assert!(false);']],
            'a block quote and a list that hold no code are kept as they are' => ["> quoted [x]\n> - a\n\n1. one\n2. two\n\n* * *", ['/// > quoted \\[x\\]', '/// > - a', '///', '/// 1. one', '/// 2. two', '///', '/// * * *']],
        ];
    }

    public function test_the_lines_take_the_indent_and_the_marker_they_are_given(): void
    {
        $this->assertSame(['    /// A.', '    ///', '    /// B.'], Docs::lines(4, "A.\n\nB."));
        $this->assertSame(['//! A.', '//!', '//! B.'], Docs::lines(0, "A.\n\nB.", '//!'));
    }

    public function test_a_doc_line_keeps_its_length(): void
    {
        $long = str_repeat('word ', 60).'end.';

        $this->assertSame(['        /// '.$long], Docs::lines(8, $long));
    }

    public function test_a_code_span_holds_any_text(): void
    {
        $this->assertSame('`a`', Docs::code('a'));
        $this->assertSame('``a`b``', Docs::code('a`b'));
        $this->assertSame('```a``b`c```', Docs::code('a``b`c'));
        $this->assertSame('`` `a ``', Docs::code('`a'));
        $this->assertSame('`` a` ``', Docs::code('a`'));
        $this->assertSame('`a b`', Docs::code("a\n  b"));
        $this->assertSame('`/things/{id}`', Docs::code('/things/{id}'));
    }
}
