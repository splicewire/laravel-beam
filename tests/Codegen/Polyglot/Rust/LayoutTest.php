<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot\Rust;

use PHPUnit\Framework\TestCase;
use Splicewire\Beam\Codegen\Polyglot\Rust\Layout;
use Splicewire\Beam\Codegen\Polyglot\Rust\TypeText;
use Splicewire\Beam\Codegen\Polyglot\Rust\Unemittable;
use Splicewire\Beam\Codegen\Polyglot\Rust\UnemittableReason;
use Splicewire\Beam\Codegen\Polyglot\Rust\Unlayoutable;

/**
 * The line breaks the Rust emitter writes, as text.
 *
 * Whether `rustfmt` agrees with them is not asserted here: that takes `rustfmt`, and it is the `polyglot:rust-layout`
 * command's proof, swept over every width where a rule changes. This holds the shapes still and says what is refused.
 */
final class LayoutTest extends TestCase
{
    public function test_a_line_fits_the_width_or_is_refused(): void
    {
        $this->assertSame('    use crate::runtime;', Layout::line(4, 'use crate::runtime;'));
        $this->assertSame(100, strlen(Layout::line(4, str_repeat('x', 96))));

        $this->expectException(Unlayoutable::class);
        $this->expectExceptionMessage('a line of 101 columns has no measured break');

        Layout::line(4, str_repeat('x', 97));
    }

    public function test_a_call_stays_on_one_line_while_its_arguments_are_narrow(): void
    {
        $this->assertSame(['        request.query("kind", &input.kind);'], Layout::call(8, 'request.query', ['"kind"', '&input.kind']));
        $this->assertSame(['        request.send().await?'], Layout::call(8, 'request.send', [], '.await?'));
    }

    public function test_a_call_with_wide_arguments_puts_each_on_its_own_line(): void
    {
        $this->assertSame([
            '        request.member_or_json(',
            '            "configuration_overrides_by_name",',
            '            &input.configuration_overrides_by_name,',
            '            "{}",',
            '        )?;',
        ], Layout::call(8, 'request.member_or_json', ['"configuration_overrides_by_name"', '&input.configuration_overrides_by_name', '"{}"'], '?;'));
    }

    public function test_an_argument_too_wide_for_its_own_line_is_refused(): void
    {
        $this->expectException(Unlayoutable::class);

        Layout::call(8, 'request.path_arg', ['"'.str_repeat('a', 90).'"', 'x']);
    }

    public function test_a_binding_is_laid_out_as_its_call_is(): void
    {
        $this->assertSame(
            ['        let mut request = self.client.request(runtime::Method::Get, "/api/things");'],
            Layout::let(8, 'mut request', 'self.client.request', ['runtime::Method::Get', '"/api/things"']),
        );
    }

    public function test_a_signature_breaks_its_parameters_when_it_does_not_fit(): void
    {
        $this->assertSame(
            ['    pub fn get(&self, id: &str) -> Result<types::Thing, runtime::Error> {'],
            Layout::signature(4, 'pub fn get', ['&self', 'id: &str'], 'Result<types::Thing, runtime::Error>'),
        );

        $this->assertSame([
            '    pub async fn get_first_thing_of_a_tenant(',
            '        &self,',
            '        tenant_identifier: &str,',
            '        thing_identifier: &str,',
            '        input: GetThingInput,',
            '    ) -> Result<types::Thing, runtime::Error> {',
        ], Layout::signature(4, 'pub async fn get_first_thing_of_a_tenant', ['&self', 'tenant_identifier: &str', 'thing_identifier: &str', 'input: GetThingInput'], 'Result<types::Thing, runtime::Error>'));
    }

    public function test_a_field_moves_its_type_to_the_next_line_before_it_breaks_the_type(): void
    {
        $this->assertSame(['    pub name: Option<String>,'], Layout::field(4, 'pub name', TypeText::of('Option', TypeText::of('String'))));

        $record = str_repeat('Record', 13);
        $this->assertSame(
            ['    pub the_longest_field_name:', '        Option<'.$record.'>,'],
            Layout::field(4, 'pub the_longest_field_name', TypeText::of('Option', TypeText::of($record))),
        );

        $longer = str_repeat('Record', 14);
        $this->assertSame(
            ['    pub held: Option<', '        Vec<'.$longer.'>,', '    >,'],
            Layout::field(4, 'pub held', TypeText::of('Option', TypeText::of('Vec', TypeText::of($longer)))),
        );
    }

    public function test_a_type_with_nothing_left_to_break_is_refused(): void
    {
        $this->expectException(Unlayoutable::class);

        Layout::field(4, 'pub held', TypeText::of('Option', TypeText::of('Vec', TypeText::of(str_repeat('Record', 15)))));
    }

    public function test_an_attribute_an_arm_a_literal_and_an_impl_break_as_measured(): void
    {
        $this->assertSame(['    #[serde(rename = "created_at")]'], Layout::attribute(4, 'serde', 'rename = "created_at"'));
        $this->assertSame(['            Self::DarkBlue => "dark-blue",'], Layout::arm(12, 'Self::DarkBlue', '"dark-blue"'));
        $this->assertSame(['        Self { client }'], Layout::literal(8, 'Self', ['client']));
        $this->assertSame(['        Self {', '            name,', '            slug: None,', '            limit: None,', '        }'], Layout::literal(8, 'Self', ['name', 'slug: None', 'limit: None']));
        $this->assertSame(["impl<'de> serde::Deserialize<'de> for Shade {"], Layout::implementation(0, "<'de> serde::Deserialize<'de>", 'Shade'));

        $long = str_repeat('Name', 22);
        $this->assertSame(["impl<'de> serde::Deserialize<'de>", '    for '.$long, '{'], Layout::implementation(0, "<'de> serde::Deserialize<'de>", $long));
    }

    public function test_modules_are_in_byte_order_by_their_bare_names(): void
    {
        $this->assertSame(['enums', 'r#match', 'nodes', 'types'], Layout::modules(['types', 'r#match', 'enums', 'nodes']));
        $this->assertSame(['a_b', 'ab', 'r#type', 'types'], Layout::modules(['types', 'ab', 'r#type', 'a_b']));
    }

    public function test_the_widths_are_the_measured_ones(): void
    {
        $this->assertSame([100, 60, 18, 10], [Layout::WIDTH, Layout::ARGUMENTS, Layout::LITERAL, Layout::PACKED]);
        $this->assertSame('        ', Layout::pad(8));
    }

    public function test_the_emitter_reports_a_refused_layout_as_its_own_refusal(): void
    {
        try {
            Unemittable::unlessUnlayoutable('GET /things', static fn (): string => Layout::line(0, str_repeat('x', 120)));
        } catch (Unemittable $refused) {
            $this->assertSame(UnemittableReason::Layout, $refused->reason);
            $this->assertSame('GET /things', $refused->where);
            $this->assertStringContainsString('120 columns', $refused->getMessage());

            return;
        }

        $this->fail('A line past the width was written.');
    }
}
