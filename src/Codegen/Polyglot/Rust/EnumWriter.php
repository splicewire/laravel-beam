<?php

namespace Splicewire\Beam\Codegen\Polyglot\Rust;

use Splicewire\Beam\Codegen\Polyglot\Surface\EnumType;

/**
 * `src/api/enums.rs`: every enum of the surface.
 *
 * An enum has a variant for each declared case and `Unknown` for a value the API has added since the client was
 * generated, so a new case never fails a decode (contract section 5). `serde` cannot derive that, so the conversions
 * are written out: the wire value of a variant, the variant of a wire value, and the two `serde` traits over them.
 */
final class EnumWriter
{
    /**
     * @param  list<EnumType>  $enums
     */
    public static function file(array $enums): string
    {
        $lines = [RustClientGenerator::HEADER, '', '//! The enums the records and the arguments use.'];

        if ($enums !== []) {
            array_push($lines, '', '#![allow(clippy::enum_variant_names)]', '', 'use crate::runtime;');
        }

        $written = [];

        foreach ($enums as $enum) {
            $where = "enum {$enum->name}";
            $name = Names::type($enum->name, $where);

            if (isset($written[$name])) {
                throw new Unemittable(UnemittableReason::NameTwice, $where, "It would be the Rust enum [{$name}], which the enum [{$written[$name]}] already is.");
            }

            $written[$name] = $enum->name;

            array_push($lines, '', ...Unemittable::unlessUnlayoutable($where, static fn (): array => self::enum($enum, $name, $where)));
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @return list<string>
     */
    private static function enum(EnumType $enum, string $name, string $where): array
    {
        $text = match ($enum->backing) {
            'string' => true,
            'int' => false,
            default => throw new Unemittable(UnemittableReason::EnumCases, $where, "Its backing type [{$enum->backing}] is neither a string nor an int."),
        };

        if ($enum->cases === []) {
            throw new Unemittable(UnemittableReason::EnumCases, $where, 'It declares no case, so no value of it could be sent.');
        }

        /** @var array<string, string> $variants variant => the case as a Rust literal */
        $variants = [];
        $docs = [];

        foreach ($enum->cases as $case) {
            if ($text ? ! is_string($case) : ! is_int($case)) {
                throw new Unemittable(UnemittableReason::EnumCases, $where, 'Its case ['.json_encode($case)."] is not a value of its backing type [{$enum->backing}].");
            }

            $variant = Names::variant((string) $case, $where);

            if (isset($variants[$variant])) {
                throw new Unemittable(UnemittableReason::NameTwice, $where, "Its case [{$case}] would be the variant [{$variant}], which another of its cases already is.");
            }

            $variants[$variant] = is_string($case) ? Literal::string($case) : (string) $case;
            $docs[$variant] = Docs::code((string) $case);
        }

        $lines = [
            '/// One of the values the API declares, or `Unknown` for a value it has added since.',
            '#[derive(Clone, Debug, PartialEq, Eq, Hash)]',
            Layout::line(0, "pub enum {$name} {"),
        ];

        foreach (array_keys($variants) as $variant) {
            array_push($lines, '    /// '.$docs[$variant], Layout::line(4, $variant.','));
        }

        array_push(
            $lines,
            '    /// A value this client does not know.',
            $text ? '    Unknown(String),' : '    Unknown(i64),',
            '}',
            '',
            Layout::line(0, "impl {$name} {"),
            '    /// The value as it is on the wire.',
            $text ? '    pub fn as_str(&self) -> &str {' : '    pub fn as_i64(&self) -> i64 {',
            '        match self {',
        );

        foreach ($variants as $variant => $literal) {
            array_push($lines, ...Layout::arm(12, 'Self::'.$variant, $literal));
        }

        array_push($lines, ...[
            $text ? '            Self::Unknown(value) => value,' : '            Self::Unknown(value) => *value,',
            '        }',
            '    }',
            '}',
            '',
            ...Layout::implementation(0, $text ? ' From<&str>' : ' From<i64>', $name),
            $text ? '    fn from(value: &str) -> Self {' : '    fn from(value: i64) -> Self {',
            '        match value {',
        ]);

        foreach ($variants as $variant => $literal) {
            array_push($lines, ...Layout::arm(12, $literal, 'Self::'.$variant));
        }

        array_push($lines, ...[
            $text ? '            other => Self::Unknown(other.to_owned()),' : '            other => Self::Unknown(other),',
            '        }',
            '    }',
            '}',
            '',
            ...Layout::implementation(0, ' runtime::Scalar', $name),
            '    fn wire(&self) -> String {',
            $text ? '        self.as_str().to_owned()' : '        self.as_i64().to_string()',
            '    }',
            '}',
            '',
            ...Layout::implementation(0, ' serde::Serialize', $name),
            '    fn serialize<S: serde::Serializer>(&self, serializer: S) -> Result<S::Ok, S::Error> {',
            $text ? '        serializer.serialize_str(self.as_str())' : '        serializer.serialize_i64(self.as_i64())',
            '    }',
            '}',
            '',
            ...Layout::implementation(0, "<'de> serde::Deserialize<'de>", $name),
            "    fn deserialize<D: serde::Deserializer<'de>>(deserializer: D) -> Result<Self, D::Error> {",
            $text
                ? '        let value = <String as serde::Deserialize>::deserialize(deserializer)?;'
                : '        let value = <i64 as serde::Deserialize>::deserialize(deserializer)?;',
            '',
            $text ? '        Ok(Self::from(value.as_str()))' : '        Ok(Self::from(value))',
            '    }',
            '}',
        ]);

        return $lines;
    }
}
