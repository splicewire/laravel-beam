<?php

namespace Splicewire\Beam\Codegen\Polyglot\Go;

use Splicewire\Beam\Codegen\Polyglot\Surface\EnumType;

/**
 * `api/enums.go`: every enum of the surface.
 *
 * An enum is a named type over `string` or `int64` with a constant for each case the API names. A value the API has
 * added since is still a value of the type, so it passes through as it is (contract section 5).
 */
final class EnumWriter
{
    /**
     * @param  list<EnumType>  $enums
     * @param  string  $module  the module path the client is published under
     */
    public static function file(array $enums, Scope $scope, string $module): string
    {
        $body = [];

        foreach ($enums as $enum) {
            $where = "enum {$enum->name}";
            $name = Names::exported($enum->name, $where);

            $scope->claim($name, "the enum [{$enum->name}]", $where, 'It would be the Go type');

            array_push($body, ...($body === [] ? [] : ['']), ...self::enum($enum, $name, $scope, $where));
        }

        return Source::file($module, [], false, $body);
    }

    /**
     * @return list<string>
     */
    private static function enum(EnumType $enum, string $name, Scope $scope, string $where): array
    {
        $text = match ($enum->backing) {
            'string' => true,
            'int' => false,
            default => throw new Unemittable(UnemittableReason::EnumCases, $where, "Its backing type [{$enum->backing}] is neither a string nor an int."),
        };

        if ($enum->cases === []) {
            throw new Unemittable(UnemittableReason::EnumCases, $where, 'It declares no case, so no value of it could be sent.');
        }

        $constants = [];

        foreach ($enum->cases as $case) {
            if ($text ? ! is_string($case) : ! is_int($case)) {
                throw new Unemittable(UnemittableReason::EnumCases, $where, 'Its case ['.json_encode($case, JSON_PARTIAL_OUTPUT_ON_ERROR)."] is not a value of its backing type [{$enum->backing}].");
            }

            if (is_string($case) && ! mb_check_encoding($case, 'UTF-8')) {
                throw new Unemittable(UnemittableReason::EnumCases, $where, 'Its case ['.mb_scrub($case, 'UTF-8').'] is not UTF-8, so no constant holds it as it is.');
            }

            $constant = Names::constant($name, $case, $where);

            if (isset($constants[$constant])) {
                throw new Unemittable(UnemittableReason::NameTwice, $where, "Its case [{$case}] would be the Go constant [{$constant}], which another of its cases already is.");
            }

            $scope->claim($constant, "a constant of the enum [{$enum->name}]", $where, "Its case [{$case}] would be the Go constant");

            $constants[$constant] = is_string($case) ? Literal::string($case) : (string) $case;
        }

        $width = max(array_map(strlen(...), array_keys($constants)));
        $lines = [
            ...Docs::lines(0, "{$name} is a value the API names. One it has added since passes through as it is."),
            "type {$name} ".($text ? 'string' : 'int64'),
            '',
            ...Docs::lines(0, "The values of {$name} the API names."),
            'const (',
        ];

        foreach ($constants as $constant => $value) {
            $lines[] = "\t".str_pad((string) $constant, $width)." {$name} = {$value}";
        }

        return [...$lines, ')'];
    }
}
