<?php

namespace Splicewire\Beam\Codegen\Polyglot\Go;

use Splicewire\Beam\Codegen\Polyglot\Surface\RecordField;
use Splicewire\Beam\Codegen\Polyglot\Surface\RecordType;
use Splicewire\Beam\Codegen\Polyglot\Surface\SurfaceType;
use Splicewire\Beam\Codegen\Polyglot\Surface\TypeKind;

/**
 * `api/types.go`: every record of the surface.
 *
 * A field carries its wire key in a `json` tag whatever its Go name is, so the wire never depends on how a name was
 * cased. An optional field that is unset is left out when the record is sent.
 *
 * Go's `nil` list is `null` on the wire and its empty list is left out by `omitempty`, and neither is what the API is
 * sent by the other clients. So a record with a list or a map writes its own JSON: a required one that is unset is
 * sent empty, and an optional one is left out only when it is unset. A record that is a refusal is also an error,
 * which is what `errors.As` asks of its target (contract section 6).
 */
final class RecordWriter
{
    /** What a wire key can hold and be read the same way from a struct tag by every Go the client builds on. */
    private const string KEY = '/^[A-Za-z0-9 !#$%&()*+\-.\/:;<=>?@\[\]^_{|}~]+$/D';

    /**
     * @param  list<RecordType>  $types
     * @param  list<string>  $refusals  the surface's names of the records that are refusals
     * @param  string  $module  the module path the client is published under
     */
    public static function file(array $types, array $refusals, Scope $scope, string $module): string
    {
        $mapper = new TypeMapper;
        $body = [];
        $encodes = false;

        foreach ($types as $type) {
            $where = "type {$type->name}";
            $name = $mapper->record($type->name, $where);

            $scope->claim($name, "the type [{$type->name}]", $where, 'It would be the Go struct');

            $record = self::record($type, $name, $mapper, $where);
            $marshaler = self::marshaler($type, $name, $mapper, $where);
            $encodes = $encodes || $marshaler !== [];

            array_push(
                $body,
                ...($body === [] ? [] : ['']),
                ...$record,
                ...$marshaler,
                ...(in_array($type->name, $refusals, true) ? self::error($name) : []),
            );
        }

        return Source::file($module, $mapper->usesJson() ? ['encoding/json'] : [], $encodes, $body);
    }

    /**
     * @return list<string>
     */
    private static function record(RecordType $type, string $name, TypeMapper $mapper, string $where): array
    {
        $doc = Docs::lines(0, $type->doc);

        if ($type->fields === []) {
            return [...$doc, "type {$name} struct{}"];
        }

        $fields = [];
        $written = [];

        foreach ($type->fields as $field) {
            $at = "{$where}.{$field->name}";
            $ident = Names::field($field->name, $at);

            if (isset($written[$ident])) {
                throw new Unemittable(UnemittableReason::NameTwice, $at, "It would be the Go field [{$ident}], which the field [{$written[$ident]}] already is.");
            }

            $written[$ident] = $field->name;
            $fields[] = [$ident, $mapper->text($field->type, $at), self::tag($field, $at), Docs::lines(1, $field->doc)];
        }

        return [...$doc, "type {$name} struct {", ...Fields::lines(1, $fields), '}'];
    }

    /** The tag that names a field's wire key. An optional field is left out of what is sent when it is unset. */
    private static function tag(RecordField $field, string $where): string
    {
        if (preg_match(self::KEY, $field->name) !== 1) {
            throw new Unemittable(UnemittableReason::FieldKey, $where, "Its wire key [{$field->name}] holds a character a struct tag does not carry the same way on every Go the client builds on. A key is ASCII letters, digits, spaces and punctuation other than a comma, a quote of either kind, a backtick and a backslash.");
        }

        return '`json:"'.$field->name.($field->type->kind === TypeKind::Optional ? ',omitempty' : '').'"`';
    }

    /**
     * The method that writes a record with a list or a map as JSON. A record without one has none.
     *
     * @return list<string>
     */
    private static function marshaler(RecordType $type, string $name, TypeMapper $mapper, string $where): array
    {
        $required = [];
        $optional = [];

        foreach ($type->fields as $field) {
            $at = "{$where}.{$field->name}";
            $held = self::held($field->type);

            if ($held === null) {
                continue;
            }

            $ident = Names::field($field->name, $at);
            $text = $mapper->text($held, $at);

            if ($field->type->kind === TypeKind::Optional) {
                $optional[] = [$ident, '*'.$text, self::tag($field, $at), []];
            } else {
                $required[] = [$ident, $text];
            }
        }

        if ($required === [] && $optional === []) {
            return [];
        }

        $lines = [
            '',
            ...Docs::lines(0, 'MarshalJSON writes an unset required list or map as empty and leaves out an unset optional one.'),
            "func (r {$name}) MarshalJSON() ([]byte, error) {",
            "\ttype record {$name}",
        ];

        foreach ($required as [$ident, $text]) {
            array_push($lines, "\tif r.{$ident} == nil {", "\t\tr.{$ident} = {$text}{}", "\t}");
        }

        if ($optional === []) {
            return [...$lines, "\treturn runtime.Encode(record(r))", '}'];
        }

        array_push($lines, ...["\tsent := struct {", "\t\trecord", ...Fields::lines(2, $optional), "\t}{record: record(r)}"]);

        foreach ($optional as [$ident]) {
            array_push($lines, "\tif r.{$ident} != nil {", "\t\tsent.{$ident} = &r.{$ident}", "\t}");
        }

        return [...$lines, "\treturn runtime.Encode(sent)", '}'];
    }

    /** The list or map a field holds, under whatever makes it optional. Null when the field holds neither. */
    private static function held(SurfaceType $type): ?SurfaceType
    {
        for ($at = $type; $at !== null && $at->kind === TypeKind::Optional; $at = $at->inner) {
            continue;
        }

        return $at !== null && in_array($at->kind, [TypeKind::ListOf, TypeKind::MapOf], true) ? $at : null;
    }

    /**
     * @return list<string>
     */
    private static function error(string $name): array
    {
        return [
            '',
            ...Docs::lines(0, 'Error says which refusal this is. Its fields hold what the API said.'),
            "func (r *{$name}) Error() string {",
            "\treturn ".Literal::string("splicewire: the request was refused ({$name})"),
            '}',
        ];
    }
}
