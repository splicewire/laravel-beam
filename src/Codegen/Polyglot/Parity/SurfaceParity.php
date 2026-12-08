<?php

namespace Splicewire\Beam\Codegen\Polyglot\Parity;

use Splicewire\Beam\Codegen\Polyglot\Surface\Arg;
use Splicewire\Beam\Codegen\Polyglot\Surface\ArgLocation;
use Splicewire\Beam\Codegen\Polyglot\Surface\BodyKind;
use Splicewire\Beam\Codegen\Polyglot\Surface\Method;
use Splicewire\Beam\Codegen\Polyglot\Surface\Request;
use Splicewire\Beam\Codegen\Polyglot\Surface\ReturnsKind;
use Splicewire\Beam\Codegen\Polyglot\Surface\Service;
use Splicewire\Beam\Codegen\Polyglot\Surface\Surface;
use Splicewire\Beam\Codegen\Polyglot\Surface\SurfaceType;
use Splicewire\Beam\Codegen\Polyglot\Surface\TypeKind;

/**
 * Compares a surface with the PHP client generated from the same model and options, and lists every difference.
 * An empty list is the proof that Go and Rust are about to be given the client PHP already has.
 *
 * The two sides are produced by different code: {@see \Splicewire\Beam\Codegen\Polyglot\SurfaceResolver} resolves
 * the surface, and the PHP side is what {@see PhpClientReader} read out of the PHP generator's output. Compared:
 * the services and their request classes, both ways; for a request its verb, its path and which argument fills
 * each placeholder, every argument by position (name, required, value when unset, type), its body kind and members
 * in order, and its query parameters and families; for a request its methods in order (name, fixed arguments, how
 * the result is read, and the refusals PHP dispatches), and every argument a method takes and passes on: the raw
 * method's own parameter and the typed method's in the same position (name, required, value when unset, type), and
 * for a member of a payload array whether it may be left out and what is sent when it is.
 *
 * Not compared, because PHP has no counterpart: the record and enum types (PHP reads responses through adapters);
 * what a method returns when PHP has no typed method for it; and the refusals of a method PHP gives no dispatch.
 *
 * @phpstan-import-type PhpParam from PhpClient
 * @phpstan-import-type PhpRequest from PhpClient
 * @phpstan-import-type PhpArgument from PhpClient
 * @phpstan-import-type PhpMethod from PhpClient
 */
final class SurfaceParity
{
    /** @var list<string> */
    private array $differences = [];

    /**
     * @param  array<string, array{name?: string, returns?: string}>  $overrides
     */
    private function __construct(
        private readonly Surface $surface,
        private readonly PhpClient $php,
        private readonly array $overrides,
    ) {}

    /**
     * @param  array<string, array{name?: string, returns?: string}>  $overrides  the `methods` option the surface was resolved with: the method names and raw returns the host declares Go and Rust to differ in. A name it gives is not compared with PHP's
     * @return list<string> one line per difference, each naming the service, the request or method, and both sides
     */
    public static function differences(Surface $surface, PhpClient $php, array $overrides = []): array
    {
        $parity = new self($surface, $php, $overrides);
        $parity->compare();

        return $parity->differences;
    }

    private function compare(): void
    {
        $domains = array_map(fn (Service $service): string => $service->domain, $this->surface->services);
        foreach (array_diff($domains, $this->php->domains()) as $domain) {
            $this->differ($domain, 'The surface has this service and the PHP client has no resource or request class for it.');
        }
        foreach (array_diff($this->php->domains(), $domains) as $domain) {
            $this->differ($domain, 'The PHP client has a resource or request class for this domain and the surface has no service for it.');
        }

        foreach ($this->surface->services as $service) {
            if (! in_array($service->domain, $this->php->domains(), true)) {
                continue;
            }
            $requests = [];
            foreach ($service->requests() as $request) {
                $requests[$request->name] = $request;
            }
            $classes = $this->php->requestsOf($service->domain);
            foreach (array_diff(array_keys($requests), array_keys($classes)) as $name) {
                $this->differ($service->domain, "The surface has the request [{$name}] ({$requests[$name]->key}) and the PHP client has no such request class.");
            }
            foreach (array_diff(array_keys($classes), array_keys($requests)) as $name) {
                $this->differ($service->domain, "The PHP client has the request class [{$name}] and the surface has no request of that name.");
            }

            foreach ($requests as $name => $request) {
                if (isset($classes[$name])) {
                    $this->request($service->domain, $request, $classes[$name]);
                }
            }
            $this->methods($service);
        }
    }

    /**
     * @param  PhpRequest  $class
     */
    private function request(string $domain, Request $request, array $class): void
    {
        $where = "{$domain}/{$request->name} ({$request->key})";

        if (strtoupper($request->verb) !== strtoupper($class['verb'])) {
            $this->differ($where, "The verb is {$request->verb} in the surface and {$class['verb']} in PHP.");
        }

        $args = $request->args();
        [$params, $fileNameAt] = self::withoutFileName($class['params']);
        if (($request->body->fileArg !== null) !== ($fileNameAt !== null)) {
            $this->differ($where, $fileNameAt === null
                ? "The surface sends the file [{$request->body->fileArg}] and the PHP constructor has no file with a file name."
                : 'The PHP constructor takes a file with a file name and the surface has no file argument.');
        }
        if (count($args) !== count($params)) {
            $this->differ($where, 'The surface has the arguments ['.implode(', ', array_map(fn (Arg $arg): string => $arg->name, $args))
                .'] and the PHP constructor has ['.implode(', ', array_column($params, 'name')).'].');

            return;
        }

        // The name PHP gives each argument is the one its primary method takes it by; an argument the method fixes
        // or reads out of a payload array keeps its constructor name.
        $primary = $this->php->methodsSending($domain, $request->name)[0] ?? null;
        $passed = $primary === null ? [] : self::without($primary['arguments'], $fileNameAt);
        $ctorOf = [];
        foreach ($args as $index => $arg) {
            $param = $params[$index];
            $ctorOf[$arg->name] = $param['name'];
            $named = ($passed[$index]['kind'] ?? null) === 'variable' ? (string) $passed[$index]['name'] : $param['name'];
            $what = "The argument {$index}";

            if ($arg->name !== $named) {
                $this->differ($where, "{$what} is [{$arg->name}] in the surface and [{$named}] in PHP.");
            }
            if ($arg->required !== ! $param['hasDefault']) {
                $this->differ($where, "{$what} [{$arg->name}] is ".($arg->required ? 'required' : 'optional').' in the surface and '.($param['hasDefault'] ? 'optional' : 'required').' in PHP.');
            } elseif ($param['hasDefault'] && $arg->unset !== $param['default']) {
                $this->differ($where, "{$what} [{$arg->name}] is ".json_encode($arg->unset).' when unset in the surface and '.json_encode($param['default']).' in PHP.');
            }
            $type = $this->phpType($arg->type);
            if ($type !== ltrim($param['type'], '?')) {
                $this->differ($where, "{$what} [{$arg->name}] is {$arg->type->describe()} in the surface, which PHP would type as {$type}; the PHP constructor types it as {$param['type']}.");
            }
        }

        // The path: the same text, and each placeholder filled from the same argument.
        $wires = [];
        foreach ($request->pathArgs as $arg) {
            $wires[$arg->wire] = $ctorOf[$arg->name];
        }
        $path = preg_replace_callback('/\{(\w+)\}/', fn (array $m): string => '{'.($wires[$m[1]] ?? '?').'}', $request->path);
        if ($path !== $class['path']) {
            $this->differ($where, "The path, with each placeholder named by the PHP property that fills it, is [{$path}] in the surface and [{$class['path']}] in PHP.");
        }

        // The body.
        if ($request->body->kind->value !== $class['body']) {
            $this->differ($where, "The body is {$request->body->kind->value} in the surface and {$class['body']} in PHP.");
        } elseif ($request->body->kind === BodyKind::Collapsed) {
            $name = $request->body->args[0]->name ?? '';
            if (($ctorOf[$name] ?? null) !== $class['collapsed']) {
                $this->differ($where, "The whole body is the argument [{$name}] in the surface and the property [{$class['collapsed']}] in PHP.");
            }
        } else {
            $members = [];
            foreach ($request->body->members as $member) {
                $arg = $request->arg($member->arg);
                $entry = ['wire' => $member->wire, 'accessor' => $ctorOf[$member->arg] ?? '?', 'part' => 'value', 'bool' => false];
                if ($request->body->kind === BodyKind::Multipart) {
                    $entry['part'] = match (true) {
                        $member->arg === $request->body->fileArg => 'file',
                        $arg?->type->kind === TypeKind::ListOf => 'list',
                        default => 'scalar',
                    };
                    $entry['bool'] = $arg?->type->kind === TypeKind::Bool;
                }
                $members[] = $entry;
            }
            if ($members !== $class['members']) {
                $this->differ($where, 'The body members are '.self::members($members).' in the surface and '.self::members($class['members']).' in PHP.');
            }
        }

        // The query.
        $query = [];
        $families = [];
        foreach ($request->queryArgs as $arg) {
            if ($arg->location === ArgLocation::QueryFamily) {
                $families[$arg->wire] = $ctorOf[$arg->name];
            } else {
                $query[$arg->wire] = $ctorOf[$arg->name];
            }
        }
        if ($query !== $class['query']) {
            $this->differ($where, 'The query parameters are '.json_encode((object) $query).' in the surface and '.json_encode((object) $class['query']).' in PHP.');
        }
        if ($families !== $class['families']) {
            $this->differ($where, 'The query families are '.json_encode((object) $families).' in the surface and '.json_encode((object) $class['families']).' in PHP.');
        }
        foreach ($request->dropped as $dropped) {
            if (isset($class['query'][$dropped->wire])) {
                $this->differ($where, "The surface lists [{$dropped->wire}] as a parameter PHP does not send, and PHP sends it.");
            }
        }
    }

    private function methods(Service $service): void
    {
        $domain = $service->domain;
        $byRequest = [];
        foreach ($service->methods as $method) {
            $byRequest[$method->request->name][] = $method;
        }
        foreach ($this->php->methods[$domain] ?? [] as $sends) {
            if (! isset($byRequest[substr($sends['request'], strlen($domain) + 1)]) || ! str_starts_with($sends['request'], $domain.'/')) {
                $this->differ($domain, 'The PHP resource method ['.($sends['typed'] ?? $sends['raw'])."] sends [{$sends['request']}], which is not a request of this service in the surface.");
            }
        }

        // PHP writes a resource in the model's operation order and the surface keeps the registry's, so the methods
        // are compared request by request: the primary method first, then one per variant.
        foreach ($byRequest as $class => $methods) {
            if (! isset($this->php->requests["{$domain}/{$class}"])) {
                continue;
            }
            $php = $this->php->methodsSending($domain, $class);
            if (count($php) !== count($methods)) {
                $this->differ("{$domain}/{$class} ({$methods[0]->request->key})", 'The surface has the methods ['.implode(', ', array_map(fn (Method $method): string => $method->name, $methods))
                    .'] and the PHP resource sends it with ['.implode(', ', array_map(fn (array $sends): string => $sends['typed'] ?? $sends['raw'], $php)).'].');

                continue;
            }
            foreach ($methods as $index => $method) {
                $this->method($domain, $method, $php[$index], $index === 0);
            }
        }
    }

    /**
     * @param  PhpMethod  $sends
     */
    private function method(string $domain, Method $method, array $sends, bool $primary): void
    {
        $request = $method->request;
        $name = $sends['typed'] ?? $sends['raw'];
        $where = "{$domain}::{$method->name} ({$request->key})";

        $override = $primary ? ($this->overrides[$request->key]['name'] ?? null) : null;
        if ($method->name !== ($override ?? $name)) {
            $this->differ($where, $override === null
                ? "The method is named [{$method->name}] in the surface and [{$name}] in PHP."
                : "The methods option names the method [{$override}] and the surface names it [{$method->name}].");
        }

        $class = $this->php->requests[$sends['request']];
        [$params, $fileNameAt] = self::withoutFileName($class['params']);
        $passed = self::without($sends['arguments'], $fileNameAt);
        $args = $request->args();
        if (count($passed) !== count($args)) {
            // The request comparison has already reported the arguments.
            return;
        }
        $binds = [];
        foreach ($args as $at => $arg) {
            $given = $passed[$at];
            // An argument the surface fixes and PHP takes is reported once, below, as what the method fixes.
            $bound = array_key_exists($arg->name, $method->binds);
            if ($given['kind'] === 'constant') {
                $binds[$arg->name] = $given['value'];
            } elseif ($given['kind'] === 'variable' && ! $bound) {
                if ($given['name'] !== $arg->name) {
                    $this->differ($where, "The surface names the argument [{$arg->name}] and this PHP method takes it as [{$given['name']}].");
                }
                $this->taken($where, $arg, $sends, (string) $given['name'], $params[$at] ?? null);
            } elseif ($given['kind'] === 'payload') {
                if ($given['wire'] !== $arg->wire) {
                    $this->differ($where, "The argument [{$arg->name}] is sent as [{$arg->wire}] in the surface and read from the payload member [{$given['wire']}] in PHP.");
                }
                // Whether the member may be left out, and what is sent when it is, as the constructor's parameter
                // is held to the surface: one that says what the constructor says has been compared there.
                $ctor = $params[$at] ?? null;
                if ($bound || ($ctor !== null && $ctor['hasDefault'] === $given['optional'] && $ctor['default'] === $given['value'])) {
                    continue;
                }
                if ($arg->required === $given['optional']) {
                    $this->differ($where, "The argument [{$arg->name}] is ".($arg->required ? 'required' : 'optional')." in the surface and the payload member [{$given['wire']}] ".($given['optional'] ? 'may' : 'may not').' be left out in PHP.');
                } elseif ($given['optional'] && $arg->unset !== $given['value']) {
                    $this->differ($where, "The argument [{$arg->name}] is ".json_encode($arg->unset).' when unset in the surface and PHP sends '.json_encode($given['value'])." when the payload member [{$given['wire']}] is left out.");
                }
            }
        }
        ksort($binds);
        $fixed = $method->binds;
        ksort($fixed);
        if ($binds !== $fixed) {
            $this->differ($where, 'The method fixes '.json_encode((object) $fixed).' in the surface and '.json_encode((object) $binds).' in PHP.');
        }

        $this->returns($where, $method, $sends);
    }

    /**
     * An argument a PHP method takes and passes on. The raw method's own parameter, and the typed method's in the
     * same position, are each held to the surface's argument as the constructor's is in {@see self::request()}: the
     * typed method is the one a caller has, and a default of its own is the value the request is sent with.
     *
     * A parameter that says what the constructor's says has been compared there, so one change to the model is still
     * one difference; what is listed here is a method that differs from the surface on its own.
     *
     * @param  PhpMethod  $sends
     * @param  string  $passed  the name the raw method takes the argument by
     * @param  ?PhpParam  $ctor  the constructor parameter the argument fills
     */
    private function taken(string $where, Arg $arg, array $sends, string $passed, ?array $ctor): void
    {
        $at = array_search($passed, array_column($sends['params'], 'name'), true);
        if (! is_int($at)) {
            return;
        }
        $own = [[$sends['raw'], $sends['params'][$at]]];
        if ($sends['typed'] !== null && isset($sends['typedParams'][$at])) {
            $own[] = [$sends['typed'], $sends['typedParams'][$at]];
        }
        $what = "The argument [{$arg->name}]";
        $type = $this->phpType($arg->type);
        foreach ($own as [$name, $param]) {
            if ($param['name'] !== $arg->name && $param['name'] !== $passed) {
                $this->differ($where, "The surface names the argument [{$arg->name}] and the PHP method [{$name}] takes it as [{$param['name']}].");
            }
            $optional = $ctor !== null && $ctor['hasDefault'] === $param['hasDefault'];
            if ($arg->required !== ! $param['hasDefault']) {
                if (! $optional) {
                    $this->differ($where, "{$what} is ".($arg->required ? 'required' : 'optional').' in the surface and '.($param['hasDefault'] ? 'optional' : 'required')." in the PHP method [{$name}].");
                }
            } elseif ($param['hasDefault'] && $arg->unset !== $param['default'] && ! ($optional && $ctor['default'] === $param['default'])) {
                $this->differ($where, "{$what} is ".json_encode($arg->unset).' when unset in the surface and '.json_encode($param['default'])." in the PHP method [{$name}].");
            }
            if ($type !== ltrim($param['type'], '?') && ($ctor === null || ltrim($ctor['type'], '?') !== ltrim($param['type'], '?'))) {
                $this->differ($where, "{$what} is {$arg->type->describe()} in the surface, which PHP would type as {$type}; the PHP method [{$name}] types it as {$param['type']}.");
            }
        }
    }

    /**
     * @param  PhpMethod  $sends
     */
    private function returns(string $where, Method $method, array $sends): void
    {
        $returns = $method->returns;
        $projected = in_array($returns->kind, [ReturnsKind::Json, ReturnsKind::String], true);
        if ($projected !== ($sends['projection'] !== null)) {
            $this->differ($where, $projected
                ? 'The surface projects the JSON body and PHP does not.'
                : "PHP projects the JSON body and the surface returns {$returns->kind->value}.");
        } elseif ($sends['projection'] !== null) {
            $projection = ['type' => $returns->kind === ReturnsKind::String ? 'string' : 'array', 'path' => $returns->path, 'required' => $returns->required];
            if ($projection !== $sends['projection']) {
                $this->differ($where, 'The projection is '.json_encode($projection).' in the surface and '.json_encode($sends['projection']).' in PHP.');
            }
        }
        if (($returns->kind === ReturnsKind::Record && $sends['returns'] === 'list') || ($returns->kind === ReturnsKind::RecordList && $sends['returns'] === 'one')) {
            $this->differ($where, "The surface returns {$returns->kind->value} and PHP reads ".($sends['returns'] === 'list' ? 'a list' : 'one object').'.');
        }

        // PHP dispatches a declared refusal in a typed method that reads the whole response, and nowhere else.
        if ($sends['typed'] !== null && $sends['projection'] === null) {
            $declared = [];
            foreach ($method->refusals as $refusal) {
                $declared[$refusal->status] = $refusal->required;
            }
            $dispatched = [];
            foreach ($sends['refusals'] as $status => $required) {
                $dispatched[(string) $status] = $required;
            }
            ksort($declared);
            ksort($dispatched);
            if ($declared != $dispatched) {
                $this->differ($where, 'The refusals, by status with the members that mark one, are '.json_encode((object) $declared).' in the surface and '.json_encode((object) $dispatched).' in PHP.');
            }
        }
    }

    /** The type the PHP generator gives an argument of this surface type. */
    private function phpType(SurfaceType $type): string
    {
        return match ($type->kind) {
            TypeKind::String, TypeKind::Uuid => 'string',
            TypeKind::Int => 'int',
            TypeKind::Float => 'float',
            TypeKind::Bool => 'bool',
            TypeKind::Enum => $this->surface->enum((string) $type->name)?->backing === 'int' ? 'int' : 'string',
            TypeKind::File => 'mixed',
            default => 'array',
        };
    }

    /**
     * A PHP constructor without the `string $fileName` the generator adds after a multipart file: the surface's file
     * argument carries its own name.
     *
     * @param  list<PhpParam>  $params
     * @return array{0: list<PhpParam>, 1: ?int} the parameters, and where the file name was
     */
    private static function withoutFileName(array $params): array
    {
        foreach ($params as $index => $param) {
            if ($param['name'] === 'fileName' && $param['type'] === 'string' && ($params[$index - 1]['type'] ?? null) === 'mixed') {
                return [self::without($params, $index), $index];
            }
        }

        return [$params, null];
    }

    /**
     * @template T
     *
     * @param  list<T>  $items
     * @return list<T>
     */
    private static function without(array $items, ?int $index): array
    {
        if ($index !== null) {
            unset($items[$index]);
        }

        return array_values($items);
    }

    /**
     * @param  list<array{wire: string, accessor: string, part: string, bool: bool}>  $members
     */
    private static function members(array $members): string
    {
        return '['.implode(', ', array_map(
            fn (array $member): string => "{$member['wire']} from {$member['accessor']}".($member['part'] === 'value' ? '' : " as {$member['part']}").($member['bool'] ? ' (boolean)' : ''),
            $members,
        )).']';
    }

    private function differ(string $where, string $what): void
    {
        $this->differences[] = "[{$where}] {$what}";
    }
}
