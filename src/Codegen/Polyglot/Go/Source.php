<?php

namespace Splicewire\Beam\Codegen\Polyglot\Go;

/**
 * One generated Go file: the header that says it is generated, the package clause, the imports and the body.
 *
 * The imports are written the way `gofmt` keeps them: one block, the standard library in order, then the module's
 * runtime after a blank line.
 */
final class Source
{
    /**
     * @param  string  $module  the module path the client is published under, which its runtime is imported from
     * @param  list<string>  $standard  the standard-library packages the body names
     * @param  bool  $runtime  whether the body names the runtime
     * @param  list<string>  $body
     * @param  list<string>  $doc  the package comment, in the one file that has it
     */
    public static function file(string $module, array $standard, bool $runtime, array $body, array $doc = []): string
    {
        $lines = [GoClientGenerator::HEADER, '', ...$doc, 'package api'];

        if ($standard !== [] || $runtime) {
            sort($standard, SORT_STRING);

            array_push(
                $lines,
                '',
                'import (',
                ...array_map(static fn (string $package): string => "\t\"{$package}\"", $standard),
                ...($standard !== [] && $runtime ? [''] : []),
                ...($runtime ? ["\t\"{$module}/runtime\""] : []),
                ...[')'],
            );
        }

        if ($body !== []) {
            array_push($lines, '', ...$body);
        }

        return implode("\n", $lines)."\n";
    }
}
