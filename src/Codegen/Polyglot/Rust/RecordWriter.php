<?php

namespace Splicewire\Beam\Codegen\Polyglot\Rust;

use Splicewire\Beam\Codegen\Polyglot\Surface\RecordType;
use Splicewire\Beam\Codegen\Polyglot\Surface\TypeKind;

/**
 * `src/api/types.rs`: every record of the surface.
 *
 * A field carries its wire key in a `serde` attribute whatever its Rust name is, so the wire never depends on how a
 * name was cased. An optional field that is unset is left out when the record is sent. A record that is a refusal
 * also says how a request declares it (contract section 6).
 */
final class RecordWriter
{
    /**
     * @param  list<RecordType>  $types
     * @param  list<string>  $refusals  the emitted names of the records that are refusals
     */
    public static function file(array $types, array $refusals): string
    {
        $mapper = new TypeMapper('');
        $body = [];
        $written = [];
        $refuses = false;

        foreach ($types as $type) {
            $where = "type {$type->name}";
            $name = Names::type($type->name, $where);

            if (isset($written[$name])) {
                throw new Unemittable(UnemittableReason::NameTwice, $where, "It would be the Rust struct [{$name}], which the type [{$written[$name]}] already is.");
            }

            $written[$name] = $type->name;
            $refusal = in_array($type->name, $refusals, true);
            $refuses = $refuses || $refusal;

            array_push($body, '', ...Unemittable::unlessUnlayoutable(
                $where,
                static fn (): array => self::record($type, $name, $refusal, $mapper, $where),
            ));
        }

        return implode("\n", [
            RustClientGenerator::HEADER,
            '',
            '//! The records the services send and return.',
            ...($mapper->usesEnums() || $refuses ? [''] : []),
            ...($mapper->usesEnums() ? ['use super::enums;'] : []),
            ...($refuses ? ['use crate::runtime;'] : []),
            ...$body,
        ])."\n";
    }

    /**
     * @return list<string>
     */
    private static function record(RecordType $type, string $name, bool $refusal, TypeMapper $mapper, string $where): array
    {
        $lines = [
            ...Docs::lines(0, $type->doc),
            '#[derive(Clone, Debug, PartialEq, serde::Serialize, serde::Deserialize)]',
        ];

        if ($type->fields === []) {
            $lines[] = Layout::line(0, "pub struct {$name} {}");
        } else {
            $lines[] = Layout::line(0, "pub struct {$name} {");
            $written = [];

            foreach ($type->fields as $field) {
                $at = "{$where}.{$field->name}";
                $ident = Names::field($field->name, $at);

                if (isset($written[$ident])) {
                    throw new Unemittable(UnemittableReason::NameTwice, $at, "It would be the Rust field [{$ident}], which the field [{$written[$ident]}] already is.");
                }

                $written[$ident] = $field->name;

                array_push(
                    $lines,
                    ...Docs::lines(4, $field->doc),
                    ...Layout::attribute(4, 'serde', 'rename = '.Literal::string($field->name)),
                    ...($field->type->kind === TypeKind::Optional ? Layout::attribute(4, 'serde', 'skip_serializing_if = "Option::is_none"') : []),
                    ...Layout::field(4, 'pub '.$ident, $mapper->text($field->type, $at)),
                );
            }

            $lines[] = '}';
        }

        if ($refusal) {
            array_push(
                $lines,
                '',
                Layout::line(0, "impl {$name} {"),
                '    /// This record as the refusal a request declares for a status.',
                '    pub fn refusal(status: u16) -> runtime::Refusal {',
                '        runtime::Refusal::of::<Self>(status, &[])',
                '    }',
                '}',
            );
        }

        return $lines;
    }
}
