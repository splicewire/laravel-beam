<?php

namespace Splicewire\Beam\Codegen\Polyglot\Go;

use Splicewire\Beam\Codegen\Polyglot\Surface\Arg;
use Splicewire\Beam\Codegen\Polyglot\Surface\BodyKind;
use Splicewire\Beam\Codegen\Polyglot\Surface\Method;
use Splicewire\Beam\Codegen\Polyglot\Surface\Service;
use Splicewire\Beam\Codegen\Polyglot\Surface\TypeKind;

/**
 * `conformance/table_test.go`: how each method of the client is called with a case of the wire corpus (contract
 * section 9).
 *
 * A case names a method and gives its arguments by the names the surface gives them. The table has one function for
 * each service, by its domain, with a `case` for each method: it reads the case's arguments into the method's path
 * arguments and its input, by name, and calls the method. Everything else about a replay is hand-written beside it
 * in `replay_test.go`: reading the cases, building the client each one asks for, and comparing what was sent.
 *
 * The file is a test of its own package, `conformance`, so it reaches the client only through what the `api` package
 * exports, and it is the one generated file outside `api/`. Go has no literal that has to name every field of a
 * struct, so nothing here stops compiling when the emitter adds a field to an input. What holds the table to the
 * inputs is the replay: a case that gives an argument the table never reads fails.
 *
 * The file declares one name, `table`. A domain and a method are written as string literals, and a path argument is
 * read where it is passed, so nothing a surface names can meet a name of the harness.
 */
final readonly class TableWriter
{
    public const string PATH = 'conformance/table_test.go';

    /**
     * @param  string  $module  the module path, which the `api` package is imported from
     */
    public function __construct(private ServiceWriter $requests, private string $module) {}

    /**
     * @param  array<string, Service>  $services  by file, in the order they are written
     */
    public function file(array $services): string
    {
        $api = false;
        $entries = [];

        foreach ($services as $service) {
            [$entry, $typed] = $this->service($service);
            $api = $api || $typed;

            array_push($entries, ...$entry);
        }

        return implode("\n", [
            GoClientGenerator::HEADER,
            '',
            'package conformance',
            '',
            ...($api ? ['import '.Literal::string($this->module.'/api'), ''] : []),
            '// table is how each method of the client is called with a case of the wire corpus, by domain.',
            '//',
            '// A case names a method and gives its arguments by name. Each case of a switch here reads them',
            '// into the method\'s path arguments and its input, and calls the method. replay_test.go reads the',
            '// cases, builds the client each one asks for and compares what was sent with what the PHP client',
            '// sent.',
            ...($entries === [] ? ['var table = map[string]func(c *call){}'] : [
                'var table = map[string]func(c *call){',
                ...$entries,
                '}',
            ]),
        ])."\n";
    }

    /**
     * One service: a function that calls the method a case names.
     *
     * @return array{list<string>, bool} its lines, and whether they name the `api` package
     */
    private function service(Service $service): array
    {
        $names = $this->requests->requests($service);
        $field = Names::exported($service->domain, "service {$service->domain}");
        $cases = [];
        $api = false;

        foreach ($service->methods as $method) {
            [$case, $typed] = $this->method($method, $field, $names[$method->request->key], "{$service->domain}.{$method->name}");
            $api = $api || $typed;

            array_push($cases, ...$case);
        }

        return [[
            "\t".Literal::string($service->domain).': func(c *call) {',
            "\t\tswitch c.method {",
            ...$cases,
            "\t\tdefault:",
            "\t\t\tc.unknown()",
            "\t\t}",
            "\t},",
        ], $api];
    }

    /**
     * One method: its input read from the case, then the call with its path arguments, and what the call sent.
     *
     * @return array{list<string>, bool} its lines, and whether they name the `api` package
     */
    private function method(Method $method, string $service, RequestNames $names, string $where): array
    {
        $request = $method->request;
        $pass = ['c.ctx'];
        $lines = [];
        $api = false;

        foreach ($request->pathArgs as $arg) {
            // A path argument the method binds is not a parameter of the method.
            if (array_key_exists($arg->name, $method->binds)) {
                continue;
            }

            $type = match ($arg->type->kind) {
                TypeKind::String, TypeKind::Uuid => 'string',
                TypeKind::Int => 'int64',
                TypeKind::Enum => 'api.'.Names::exported((string) $arg->type->name, $where),
                default => throw new Unemittable(UnemittableReason::ArgumentHasNoHelper, $where, "The table has no way to read the path argument [{$arg->name}] ({$arg->type->describe()})."),
            };

            $api = $api || $arg->type->kind === TypeKind::Enum;
            $pass[] = "positional[{$type}](c, ".Literal::string($arg->name).')';
        }

        if ($names->input !== null) {
            $lines[] = "\t\t\tvar input api.{$names->input}";
            $upload = $request->body->kind === BodyKind::Multipart ? $request->body->fileArg : null;

            foreach ([...$request->body->args, ...$request->queryArgs] as $arg) {
                $read = array_key_exists($arg->name, $method->binds)
                    ? self::bound($arg, $method->binds[$arg->name], $names->fields[$arg->name], $where)
                    : self::given($arg, $names->fields[$arg->name], $arg->name === $upload);

                if ($read !== null) {
                    $lines[] = "\t\t\t".$read;
                }
            }

            $api = true;
            $pass[] = 'input';
        }

        return [[
            "\t\tcase ".Literal::string($method->name).':',
            ...$lines,
            "\t\t\tc.sent(c.client.{$service}.".Names::method($method->name, $where).'('.implode(', ', $pass).'))',
        ], $api];
    }

    /**
     * What a field is given when the method binds its argument, which is then not the caller's to give: a required
     * one has to be the constant already, and an optional one is left for the method to fill in.
     */
    private static function bound(Arg $arg, mixed $value, string $field, string $where): ?string
    {
        if (! $arg->required) {
            return null;
        }

        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

        return is_string($json)
            ? 'c.fixed('.Literal::string($json).", &input.{$field})"
            : throw new Unemittable(UnemittableReason::BindValue, $where, "It binds [{$arg->name}] to a value JSON has no form for.");
    }

    /** What a field is given from a case: the case's argument of its name. */
    private static function given(Arg $arg, string $field, bool $file): string
    {
        $name = Literal::string($arg->name);

        return match (true) {
            $file => "c.file({$name}, &input.{$field})",
            $arg->required => "c.required({$name}, &input.{$field})",
            default => "c.optional({$name}, &input.{$field})",
        };
    }
}
