<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot\Rust;

use PHPUnit\Framework\TestCase;
use Splicewire\Beam\Codegen\Polyglot\Rust\Literal;

/**
 * A constant as Rust source: ASCII only, and every number says its type.
 */
final class LiteralTest extends TestCase
{
    public function test_a_string_is_quoted_and_everything_outside_printable_ascii_is_an_escape(): void
    {
        $this->assertSame('"two_stem"', Literal::string('two_stem'));
        $this->assertSame('""', Literal::string(''));
        $this->assertSame('"a \\"b\\" c\\\\d"', Literal::string('a "b" c\\d'));
        $this->assertSame('"\\n\\r\\t"', Literal::string("\n\r\t"));
        $this->assertSame('"na\\u{ef}ve \\u{2713} \\u{1f600}"', Literal::string("na\u{ef}ve \u{2713} \u{1F600}"));
        $this->assertSame('"\\u{0}\\u{7f}"', Literal::string("\0\u{7f}"));
        $this->assertSame('"{}"', Literal::string('{}'));
    }

    public function test_every_string_literal_is_ascii(): void
    {
        $literal = Literal::string(implode('', array_map(static fn (int $code): string => mb_chr($code, 'UTF-8'), [...range(0, 0x24F), 0x2028, 0xFEFF, 0x1F600])));

        $this->assertSame(1, preg_match('/^"[\x20-\x7E]*"$/', $literal));
    }

    public function test_a_whole_number_is_an_i64(): void
    {
        $this->assertSame('0_i64', Literal::int(0));
        $this->assertSame('-5_i64', Literal::int(-5));
        $this->assertSame('9223372036854775807_i64', Literal::int(PHP_INT_MAX));
    }

    public function test_a_number_with_a_fraction_is_an_f64_and_a_whole_number_can_be_one(): void
    {
        $this->assertSame('0.5_f64', Literal::float(0.5));
        $this->assertSame('-1.25_f64', Literal::float(-1.25));
        $this->assertSame('1.0_f64', Literal::float(1.0));
        $this->assertSame('2.0_f64', Literal::float(2));
        $this->assertSame('-3.0_f64', Literal::float(-3));
    }

    public function test_a_number_php_writes_in_a_form_rust_does_not_read_has_no_literal(): void
    {
        $this->assertNull(Literal::float(1e30));
        $this->assertNull(Literal::float(1e-7));
        $this->assertNull(Literal::float(NAN));
        $this->assertNull(Literal::float(INF));
    }

    public function test_a_boolean_is_a_keyword(): void
    {
        $this->assertSame('true', Literal::bool(true));
        $this->assertSame('false', Literal::bool(false));
    }
}
