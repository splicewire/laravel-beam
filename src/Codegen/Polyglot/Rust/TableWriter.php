<?php

namespace Splicewire\Beam\Codegen\Polyglot\Rust;

use Splicewire\Beam\Codegen\Polyglot\Surface\Arg;
use Splicewire\Beam\Codegen\Polyglot\Surface\Method;
use Splicewire\Beam\Codegen\Polyglot\Surface\Service;
use Splicewire\Beam\Codegen\Polyglot\Surface\TypeKind;

/**
 * `tests/conformance/table.rs`: how each method of the client is called with a case of the wire corpus (contract
 * section 9).
 *
 * A case names a method and gives its arguments by the names the surface gives them. For each service the table has
 * one function with an arm for each method: the arm reads the case's arguments into the method's path arguments and
 * its input, by name, and calls the method. Everything else about a replay is hand-written beside it in `replay.rs`:
 * reading the cases, building the client each one asks for, and comparing what was sent.
 *
 * The table is compiled outside the crate, so it is the one generated file that carries the crate's name, and it
 * reaches the client only through what the crate makes public. An input is written as a literal that names every
 * field, so a field the emitter adds and the table does not fill is a compile error and never a default.
 *
 * A service's function and its test take its module's name, which {@see RustClientGenerator} has already held to be
 * one of a kind. The only other names the file declares are modules, which Rust keeps apart from functions, and the
 * module of tests imports nothing, so no name here can meet another whatever a domain is called.
 */
final readonly class TableWriter
{
    public const string PATH = 'tests/conformance/table.rs';

    /**
     * @param  string  $library  the crate's library name, which is how a test reaches it
     */
    public function __construct(private ServiceWriter $requests, private string $library) {}

    /**
     * @param  array<string, Service>  $services  by module, in the order they are written
     */
    public function file(array $services): string
    {
        $api = false;
        $functions = [];
        $tests = [];

        foreach ($services as $module => $service) {
            $where = "service {$service->domain}";

            [$function, $typed] = Unemittable::unlessUnlayoutable($where, fn (): array => $this->service($service, $module));
            $api = $api || $typed;

            array_push($functions, '', ...$function);
            array_push($tests, ...($tests === [] ? [] : ['']), ...Unemittable::unlessUnlayoutable($where, static fn (): array => [
                '    #[test]',
                Layout::line(4, 'fn '.$module.'() {'),
                ...Layout::call(8, 'super::replay::domain', [Literal::string($service->domain), 'super::'.$module]),
                '    }',
            ]));
        }

        return implode("\n", [
            RustClientGenerator::HEADER,
            '',
            '//! How each method of the client is called with a case of the wire corpus.',
            '//!',
            '//! A case names a method and gives its arguments by name. Each arm here reads them into the',
            '//! method\'s path arguments and its input, and calls the method. `replay.rs` reads the cases, builds',
            '//! the client each one asks for and compares what was sent with what the PHP client sent.',
            '',
            ...($services === [] ? [] : [
                Layout::line(0, 'use '.$this->library.($api ? '::{api, runtime};' : '::runtime;')),
                '',
                'use super::replay;',
                ...$functions,
                '',
                'mod replays {',
                ...$tests,
                '}',
            ]),
        ])."\n";
    }

    /**
     * One service: a function that calls the method a case names.
     *
     * @return array{list<string>, bool} its lines, and whether they name the crate's `api` module
     */
    private function service(Service $service, string $module): array
    {
        $names = $this->requests->requests($service);
        $arms = [];
        $reads = false;
        $api = false;

        foreach ($service->methods as $method) {
            $where = "{$service->domain}.{$method->name}";
            [$arm, $given, $typed] = Unemittable::unlessUnlayoutable($where, fn (): array => $this->arm($method, $module, $names[$method->request->key], $where));
            $reads = $reads || $given;
            $api = $api || $typed;

            array_push($arms, ...$arm);
        }

        return [[
            '/// The methods of '.Docs::code($service->domain).', each called with the arguments a case gives.',
            ...Layout::signature(
                0,
                'async fn '.$module,
                // A service none of whose methods takes an argument reads no case, and an unused parameter is a warning.
                ['client: &runtime::Client', 'method: &str', ($reads ? 'given' : '_given').': &replay::Given'],
                'replay::Outcome',
            ),
            ...Layout::let(4, 'service', 'client.'.$module, []),
            '',
            '    match method {',
            ...$arms,
            Layout::line(8, '_ => replay::unknown('.Literal::string($service->domain).', method),'),
            '    }',
            '}',
        ], $api];
    }

    /**
     * One method: its path arguments, its input, the call, and what the call sent.
     *
     * @return array{list<string>, bool, bool} its lines, whether they read the case, and whether they name `api`
     */
    private function arm(Method $method, string $module, RequestNames $names, string $where): array
    {
        $request = $method->request;
        $pass = [];
        $lines = [];
        $reads = false;
        $api = false;

        foreach ($request->pathArgs as $arg) {
            // A path argument the method binds is not a parameter of the method.
            if (array_key_exists($arg->name, $method->binds)) {
                continue;
            }

            $local = 'path_'.Names::bare($names->positional[$arg->name]);
            $type = match ($arg->type->kind) {
                TypeKind::String, TypeKind::Uuid => 'String',
                TypeKind::Int => 'i64',
                TypeKind::Enum => 'api::enums::'.Names::type((string) $arg->type->name, $where),
                default => throw new Unemittable(UnemittableReason::ArgumentHasNoHelper, $where, "The table has no way to read the path argument [{$arg->name}] ({$arg->type->describe()})."),
            };

            array_push($lines, ...Layout::let(12, $local.': '.$type, 'given.required', [Literal::string($arg->name)], '?;'));
            $reads = true;
            $api = $api || $arg->type->kind === TypeKind::Enum;

            $pass[] = $arg->type->kind === TypeKind::Int ? $local : '&'.$local;
        }

        if ($names->input !== null) {
            $fields = [];

            foreach ([...$request->body->args, ...$request->queryArgs] as $arg) {
                $bound = array_key_exists($arg->name, $method->binds);
                $reads = $reads || ! $bound;
                $fields[] = $names->fields[$arg->name].': '.($bound ? self::bound($arg, $method->binds[$arg->name]) : self::given($arg, $arg->name === $request->body->fileArg));
            }

            array_push($lines, ...Layout::bound(12, 'input', 'api::'.$module.'::'.$names->input, $fields));
            $api = true;

            $pass[] = 'input';
        }

        return [[
            Layout::line(8, Literal::string($method->name).' => {'),
            ...$lines,
            ...Layout::let(12, 'call', 'service.'.Names::method($method->name, $where), $pass),
            '',
            Layout::line(12, 'replay::sent(call.await)'),
            '        }',
        ], $reads, $api];
    }

    /**
     * What a field is given when the method binds its argument, which is then not the caller's to give: a required
     * one has to be the constant already, and an optional one is filled in by the method.
     */
    private static function bound(Arg $arg, mixed $value): string
    {
        return $arg->required ? 'replay::fixed('.Literal::string(self::json($value)).')?' : 'None';
    }

    /** What a field is given from a case: the case's argument of its name. */
    private static function given(Arg $arg, bool $file): string
    {
        $name = Literal::string($arg->name);

        return match (true) {
            $file => "given.file({$name})?",
            $arg->required => "given.required({$name})?",
            default => "given.optional({$name})?",
        };
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }
}
