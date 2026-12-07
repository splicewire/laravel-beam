<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot\Go;

use PHPUnit\Framework\TestCase;
use Splicewire\Beam\Codegen\Polyglot\Go\Literal;

/**
 * A PHP value as the Go literal that holds it. The proof command is what shows Go reads these as written; these are
 * the forms, one at a time.
 */
final class LiteralTest extends TestCase
{
    public function test_a_string_is_quoted_and_everything_outside_printable_ascii_is_an_escape(): void
    {
        $this->assertSame('""', Literal::string(''));
        $this->assertSame('"two_stem"', Literal::string('two_stem'));
        $this->assertSame('"/things/{id}"', Literal::string('/things/{id}'));
        $this->assertSame('"a \\"b\\" \\\\ c"', Literal::string('a "b" \\ c'));
        $this->assertSame('"a\\nb\\rc\\td"', Literal::string("a\nb\rc\td"));
        $this->assertSame('"`$x` %s \'"', Literal::string('`$x` %s \''));
        $this->assertSame('"\\u0000\\u001b\\u007f"', Literal::string("\0\e\x7F"));
        $this->assertSame('"na\\u00efve \\u2713"', Literal::string('naïve ✓'));
        $this->assertSame('"\\u2028\\ufeff"', Literal::string("\u{2028}\u{FEFF}"));
    }

    public function test_a_character_past_the_basic_plane_is_one_escape_of_eight_digits(): void
    {
        $this->assertSame('"\\U0001f600"', Literal::string("\u{1F600}"));
        $this->assertSame('"\\U0010ffff"', Literal::string("\u{10FFFF}"));
        $this->assertSame('"\\uffff\\U00010000"', Literal::string("\u{FFFF}\u{10000}"));
    }

    public function test_every_string_literal_is_ascii(): void
    {
        foreach ([...range(0, 0x24F), 0x2028, 0xFEFF, 0x1F600] as $code) {
            $this->assertMatchesRegularExpression('/^"[\x20-\x7E]*"$/', Literal::string('a'.mb_chr($code, 'UTF-8').'b'), sprintf('U+%04X', $code));
        }
    }

    public function test_a_whole_number_says_its_type(): void
    {
        $this->assertSame('int64(0)', Literal::int(0));
        $this->assertSame('int64(25)', Literal::int(25));
        $this->assertSame('int64(-5)', Literal::int(-5));
        $this->assertSame('int64(9223372036854775807)', Literal::int(PHP_INT_MAX));
        $this->assertSame('int64(-9223372036854775808)', Literal::int(PHP_INT_MIN));
    }

    public function test_a_number_with_a_fraction_always_shows_one(): void
    {
        $this->assertSame('0.5', Literal::float(0.5));
        $this->assertSame('-0.25', Literal::float(-0.25));
        $this->assertSame('1.0', Literal::float(1.0));
        $this->assertSame('2.0', Literal::float(2));
        $this->assertSame('-3.0', Literal::float(-3));
        $this->assertSame('0.0', Literal::float(0.0));
        $this->assertSame('0.0', Literal::float(0));
    }

    /**
     * Go reads an exponent, so a number PHP writes with one is a literal as it is.
     */
    public function test_a_number_written_with_an_exponent_is_a_literal(): void
    {
        $this->assertSame('1.0e+30', Literal::float(1e30));
        $this->assertSame('1.0e-7', Literal::float(1e-7));
        $this->assertSame('-2.5e+25', Literal::float(-2.5e25));
        $this->assertSame('1.7976931348623157e+308', Literal::float(PHP_FLOAT_MAX));
    }

    /**
     * A Go constant is exact, so `-0.0` is zero to it: the sign would be lost.
     */
    public function test_a_number_no_go_constant_is_has_no_literal(): void
    {
        $this->assertNull(Literal::float(NAN));
        $this->assertNull(Literal::float(INF));
        $this->assertNull(Literal::float(-INF));
        $this->assertNull(Literal::float(-0.0));
    }

    public function test_a_boolean_is_a_keyword(): void
    {
        $this->assertSame('true', Literal::bool(true));
        $this->assertSame('false', Literal::bool(false));
    }
}
