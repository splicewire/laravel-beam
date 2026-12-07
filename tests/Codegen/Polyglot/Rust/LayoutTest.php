<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot\Rust;

use PHPUnit\Framework\Attributes\DataProvider;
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

    public function test_short_names_that_do_not_fit_the_callees_line_are_packed_on_one(): void
    {
        $names = ['&path_a', 'path_b', '&path_c', 'path_d', '&path_e', 'path_f', '&path_g', 'input'];

        $this->assertSame([
            '            let call = service.deep(',
            '                &path_a, path_b, &path_c, path_d, &path_e, path_f, &path_g, input,',
            '            );',
        ], Layout::let(12, 'call', 'service.deep', $names));

        $this->assertSame([
            '        request.deep(',
            '            &path_a, path_b, &path_c, path_d, &path_e, path_f, &path_g, input,',
            '        )?;',
        ], Layout::call(8, 'request.deep', $names, '?;'));

        // Ten columns is still short, and the packed line may end on the last column.
        $this->assertCount(3, Layout::let(12, 'call', 'service.deep', array_fill(0, 7, '&'.str_repeat('a', 9))));
        $this->assertSame(100, strlen(Layout::let(12, 'call', 'service.deep', [...array_fill(0, 7, '&'.str_repeat('a', 8)), '&bbbbb'])[1]));
    }

    /**
     * @param  list<string>  $arguments
     */
    #[DataProvider('packedListsNotMeasured')]
    public function test_a_packed_list_that_is_not_measured_is_refused(array $arguments): void
    {
        $this->expectException(Unlayoutable::class);

        Layout::let(12, 'call', 'service.deep', $arguments);
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function packedListsNotMeasured(): array
    {
        return [
            'a packed line of 101 columns, which is two' => [[...array_fill(0, 7, '&'.str_repeat('a', 8)), '&bbbbbb']],
            'a short argument that is not a name' => [['"a"', 'path_b', '&path_c', 'path_d', '&path_e', 'path_f', '&path_g', '&path_h']],
            'a short call' => [['a.len()', 'path_b', '&path_c', 'path_d', '&path_e', 'path_f', '&path_g', '&path_h']],
        ];
    }

    public function test_a_literal_bound_to_a_name_is_one_line_only_while_its_fields_are_narrow(): void
    {
        $this->assertSame(['            let input = api::things::Input { a: None };'], Layout::bound(12, 'input', 'api::things::Input', ['a: None']));
        $this->assertSame(
            ['            let input = api::things::Input { abcdefghijkl: None };'],
            Layout::bound(12, 'input', 'api::things::Input', ['abcdefghijkl: None']),
        );

        $this->assertSame([
            '            let input = api::things::Input {',
            '                abcdefghijklm: None,',
            '            };',
        ], Layout::bound(12, 'input', 'api::things::Input', ['abcdefghijklm: None']));

        $this->assertSame([
            '            let input = api::things::CreateThingInput {',
            '                name: given.required("name")?,',
            '                note: given.optional("note")?,',
            '            };',
        ], Layout::bound(12, 'input', 'api::things::CreateThingInput', ['name: given.required("name")?', 'note: given.optional("note")?']));
    }

    public function test_a_bound_literal_gives_up_one_column_on_its_opening_line_and_two_on_a_field(): void
    {
        $type = static fn (int $width): string => str_repeat('T', $width - strlen('            let input =  {'));
        $field = static fn (int $width): string => str_repeat('f', $width - strlen('                : None,')).': None';

        $this->assertSame(99, strlen(Layout::bound(12, 'input', $type(99), [$field(98)])[0]));
        $this->assertSame(98, strlen(Layout::bound(12, 'input', $type(99), [$field(98)])[1]));

        foreach ([[$type(100), $field(98)], [$type(99), $field(99)]] as [$wide, $long]) {
            try {
                Layout::bound(12, 'input', $wide, [$long]);
                $this->fail('A bound literal past its measured widths was written.');
            } catch (Unlayoutable $refused) {
                $this->assertStringContainsString('has no measured break', $refused->getMessage());
            }
        }

        // Narrow fields are one line or nothing: past the width the literal would move below its `=`.
        $this->assertSame(100, strlen(Layout::bound(12, 'input', $type(100 - strlen(' a: None };')), ['a: None'])[0]));
        $this->assertCount(1, Layout::bound(12, 'input', $type(100 - strlen(' a: None };')), ['a: None']));

        $this->expectException(Unlayoutable::class);

        Layout::bound(12, 'input', $type(101 - strlen(' a: None };')), ['a: None']);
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
