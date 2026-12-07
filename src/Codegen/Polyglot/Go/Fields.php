<?php

namespace Splicewire\Beam\Codegen\Polyglot\Go;

/**
 * The fields of a struct, in the columns `gofmt` puts them in.
 *
 * `gofmt` lines up the names, the types and the tags of fields that follow one another, and a comment line starts
 * the columns again. So a run is a field with a comment and the fields without one that follow it: in a run every
 * name is as wide as the longest, and where the fields have tags every type is too.
 */
final class Fields
{
    /**
     * @param  list<array{0: string, 1: string, 2: ?string, 3: list<string>}>  $fields  for each field its name, its
     *                                                                                  type, its tag and its comment lines as they are written
     * @return list<string>
     */
    public static function lines(int $tabs, array $fields): array
    {
        $pad = str_repeat("\t", $tabs);
        $lines = [];
        $run = [];

        foreach ($fields as $field) {
            if ($field[3] !== []) {
                array_push($lines, ...self::run($pad, $run), ...$field[3]);
                $run = [];
            }

            $run[] = $field;
        }

        array_push($lines, ...self::run($pad, $run));

        return $lines;
    }

    /**
     * The lines of one run: every name as wide as the longest, and every type that has a tag after it too.
     *
     * @param  list<array{0: string, 1: string, 2: ?string, 3: list<string>}>  $run
     * @return list<string>
     */
    private static function run(string $pad, array $run): array
    {
        $name = max([0, ...array_map(static fn (array $field): int => strlen($field[0]), $run)]);
        $type = max([0, ...array_map(static fn (array $field): int => strlen($field[1]), $run)]);
        $lines = [];

        foreach ($run as [$field, $of, $tag]) {
            $lines[] = $pad.str_pad($field, $name).' '.($tag === null ? $of : str_pad($of, $type).' '.$tag);
        }

        return $lines;
    }
}
