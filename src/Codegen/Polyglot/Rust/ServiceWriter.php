<?php

namespace Splicewire\Beam\Codegen\Polyglot\Rust;

use Splicewire\Beam\Codegen\Polyglot\Surface\Arg;
use Splicewire\Beam\Codegen\Polyglot\Surface\ArgLocation;
use Splicewire\Beam\Codegen\Polyglot\Surface\BodyKind;
use Splicewire\Beam\Codegen\Polyglot\Surface\Method;
use Splicewire\Beam\Codegen\Polyglot\Surface\Refusal;
use Splicewire\Beam\Codegen\Polyglot\Surface\Request;
use Splicewire\Beam\Codegen\Polyglot\Surface\ReturnsKind;
use Splicewire\Beam\Codegen\Polyglot\Surface\Service;
use Splicewire\Beam\Codegen\Polyglot\Surface\Surface;
use Splicewire\Beam\Codegen\Polyglot\Surface\SurfaceType;
use Splicewire\Beam\Codegen\Polyglot\Surface\TypeKind;

/**
 * `src/api/<module>.rs`: one service.
 *
 * The file holds the service with a method for each method of the surface, and for each request an input (when
 * anything but its path can be passed) and a public builder that returns the request unsent (contract sections 3 and
 * 6). A method is its builder, a send and a decode, so the wire is written once for each request however many
 * methods send it.
 *
 * Every statement is one call with plain arguments. The runtime has a helper for each way an argument travels, and an
 * argument no helper sends stops generation by name.
 */
final class ServiceWriter
{
    private TypeMapper $types;

    public function __construct(private readonly Surface $surface) {}

    /**
     * @param  string  $module  the service's module, which is also its accessor on the client
     */
    public function file(Service $service, string $module): string
    {
        $this->types = new TypeMapper('types::');

        $domain = $service->domain;
        $struct = Names::type($domain, "service {$domain}");
        $names = $this->names($service, $struct);

        $body = [
            '/// The '.Docs::code($domain).' service. Reach it with '.Docs::code('Client::'.$module).'.',
            '#[derive(Clone, Debug)]',
            Layout::line(0, "pub struct {$struct}<'a> {"),
            "    pub(super) client: &'a runtime::Client,",
            '}',
            '',
            ...RustClientGenerator::ALLOWS,
            Layout::line(0, "impl {$struct}<'_> {"),
        ];

        $written = [];

        foreach ($service->methods as $at => $method) {
            $where = "{$domain}.{$method->name}";
            $name = Names::method($method->name, $where);

            if (isset($written[$name])) {
                throw new Unemittable(UnemittableReason::NameTwice, $where, "It would be the Rust method [{$name}], which the method [{$written[$name]}] already is.");
            }

            $written[$name] = $method->name;

            array_push($body, ...($at === 0 ? [] : ['']), ...Unemittable::unlessUnlayoutable(
                $where,
                fn (): array => $this->method($method, $name, $names[$method->request->key], $where),
            ));
        }

        $body[] = '}';

        foreach ($service->requests() as $request) {
            $refusals = $this->refusals($service, $request);

            array_push($body, '', ...Unemittable::unlessUnlayoutable(
                $request->key,
                fn (): array => $this->request($request, $names[$request->key], $refusals),
            ));
        }

        $super = array_keys(array_filter(['enums' => $this->types->usesEnums(), 'types' => $this->types->usesTypes()]));

        return implode("\n", [
            RustClientGenerator::HEADER,
            '',
            '//! The '.Docs::code($domain).' service.',
            '',
            ...match (count($super)) {
                0 => [],
                1 => ["use super::{$super[0]};"],
                default => ['use super::{enums, types};'],
            },
            'use crate::runtime;',
            '',
            ...$body,
        ])."\n";
    }

    /**
     * The Rust names of every request of a service, which is what {@see TableWriter} calls its methods by.
     *
     * @return array<string, RequestNames> by request key
     */
    public function requests(Service $service): array
    {
        return $this->names($service, Names::type($service->domain, "service {$service->domain}"));
    }

    /**
     * The names of every request of the service, each checked against what the module already holds.
     *
     * @return array<string, RequestNames> by request key
     */
    private function names(Service $service, string $struct): array
    {
        $types = [$struct => "the service [{$service->domain}]"];
        $builders = [];
        $names = [];

        foreach ($service->requests() as $request) {
            $where = $request->key;
            $builder = Names::method($request->name, $where);

            if (isset($builders[$builder])) {
                throw new Unemittable(UnemittableReason::NameTwice, $where, "Its builder would be the Rust function [{$builder}], which is the builder of [{$builders[$builder]}].");
            }

            $builders[$builder] = $request->key;
            $input = null;

            if ($request->hasInput()) {
                $input = Names::type($request->name.'Input', $where);

                if (isset($types[$input])) {
                    throw new Unemittable(UnemittableReason::NameTwice, $where, "Its input would be the Rust struct [{$input}], which {$types[$input]} already is.");
                }

                $types[$input] = "the input of [{$request->key}]";
            }

            $positional = [];

            foreach ($request->pathArgs as $arg) {
                $parameter = Names::positional($arg->name, $where);

                if (in_array($parameter, $positional, true)) {
                    throw new Unemittable(UnemittableReason::NameTwice, $where, "Its path argument [{$arg->name}] would be the Rust parameter [{$parameter}], which another of its path arguments already is.");
                }

                // Inside a method the parameter would hide the function the method has to call.
                if ($parameter === $builder) {
                    throw new Unemittable(UnemittableReason::NameTwice, $where, "Its path argument [{$arg->name}] would be the Rust parameter [{$parameter}], which is also the name of its builder.");
                }

                $positional[$arg->name] = $parameter;
            }

            $fields = [];

            foreach ([...$request->body->args, ...$request->queryArgs] as $arg) {
                $field = Names::field($arg->name, $where);

                if (in_array($field, $fields, true)) {
                    throw new Unemittable(UnemittableReason::NameTwice, $where, "Its argument [{$arg->name}] would be the Rust field [{$field}], which another of its arguments already is.");
                }

                $fields[$arg->name] = $field;
            }

            $names[$request->key] = new RequestNames($builder, $input, $positional, $fields);
        }

        return $names;
    }

    /**
     * The refusals a request's builder registers. Every method of the request sends through that one builder, so
     * they have to declare the same list.
     *
     * @return list<Refusal>
     */
    private function refusals(Service $service, Request $request): array
    {
        $first = null;

        foreach ($service->methods as $method) {
            if ($method->request->key !== $request->key) {
                continue;
            }

            $first ??= $method;

            $declared = static fn (Method $of): array => array_map(static fn (Refusal $refusal): array => $refusal->toArray(), $of->refusals);

            if ($declared($method) !== $declared($first)) {
                throw new Unemittable(UnemittableReason::RefusalsDisagree, $request->key, "Its methods [{$first->name}] and [{$method->name}] declare different refusals.");
            }
        }

        return $first === null ? [] : $first->refusals;
    }

    /**
     * @return list<string>
     */
    private function method(Method $method, string $name, RequestNames $names, string $where): array
    {
        $request = $method->request;
        $pass = $names->positional;
        $binds = [];
        $notes = [];
        $mutates = false;

        foreach ($method->binds as $argument => $value) {
            $arg = $request->arg($argument);

            if ($arg === null) {
                throw new Unemittable(UnemittableReason::BindValue, $where, "It binds [{$argument}], which is not an argument of its request.");
            }

            $constant = $this->constant($arg->type, $value);

            if ($constant === null) {
                throw new Unemittable(UnemittableReason::BindValue, $where, "It binds [{$argument}] to [".self::json($value)."], which is not a constant of the type [{$arg->type->describe()}].");
            }

            if (isset($names->positional[$argument])) {
                $notes[] = '    /// Fixes '.Docs::code(Names::bare($names->positional[$argument])).' to '.Docs::code(self::json($value)).'.';
                $pass[$argument] = $arg->type->kind === TypeKind::Enum ? '&'.$constant : $constant;

                continue;
            }

            $field = $names->fields[$argument];
            $label = Literal::string(Names::bare($field));
            $notes[] = '    /// Fixes '.Docs::code(Names::bare($field)).' to '.Docs::code(self::json($value)).'.';

            if ($arg->required) {
                array_push($binds, ...Layout::call(8, 'runtime::bind_required', [$label, '&input.'.$field, $constant], '?;'));
            } else {
                array_push($binds, ...Layout::call(8, 'runtime::bind', [$label, '&mut input.'.$field, $constant], '?;'));
                $mutates = true;
            }
        }

        $parameters = ['&self'];

        foreach ($request->pathArgs as $arg) {
            if (! array_key_exists($arg->name, $method->binds)) {
                $parameters[] = $names->positional[$arg->name].': '.$this->positional($arg, $where);
            }
        }

        if ($names->input !== null) {
            $parameters[] = ($mutates ? 'mut ' : '').'input: '.$names->input;
        }

        $returns = match ($method->returns->kind) {
            ReturnsKind::Raw => 'runtime::Response',
            ReturnsKind::Record => $this->returned($method, $where),
            ReturnsKind::RecordList => 'Vec<'.$this->returned($method, $where).'>',
            ReturnsKind::Json => 'serde_json::Value',
            ReturnsKind::String => 'String',
        };

        $send = Layout::let(8, 'response', 'self.client.send', ['request'], '.await?;');
        $doc = Docs::lines(4, $method->doc);

        return [
            ...$doc,
            ...($doc === [] ? [] : ['    ///']),
            '    /// Sends '.Docs::code($request->verb.' '.$request->path).'.',
            ...$notes,
            ...(count($parameters) > 7 ? ['    #[allow(clippy::too_many_arguments)]'] : []),
            ...Layout::signature(4, 'pub async fn '.$name, $parameters, "Result<{$returns}, runtime::Error>"),
            ...$binds,
            ...Layout::let(8, 'request', $names->builder, [...array_values($pass), ...($names->input === null ? [] : ['input'])], '?;'),
            ...match ($method->returns->kind) {
                ReturnsKind::Raw => ['', Layout::line(8, 'self.client.send(request).await')],
                ReturnsKind::Record => [...$send, '', Layout::line(8, 'response.data()')],
                ReturnsKind::RecordList => [...$send, '', Layout::line(8, 'response.data_list()')],
                ReturnsKind::Json => [...$send, ...$this->found($method), '', Layout::line(8, 'Ok(found.json())')],
                ReturnsKind::String => [...$send, ...$this->found($method), '', Layout::line(8, 'found.string()')],
            },
            '    }',
        ];
    }

    private function returned(Method $method, string $where): string
    {
        if ($method->returns->type === null) {
            throw new Unemittable(UnemittableReason::TypeHasNoRustForm, $where, 'It returns a record and does not name one.');
        }

        return $this->types->record($method->returns->type, $where);
    }

    /**
     * The value a method returns as JSON or as a string: taken at its path, then held to its required members.
     *
     * @return list<string>
     */
    private function found(Method $method): array
    {
        $lines = $method->returns->path === null
            ? Layout::let(8, 'found', 'response.find', [], '?;')
            : Layout::let(8, 'found', 'response.find_at', [Literal::string($method->returns->path)], '?;');

        foreach ($method->returns->required as $member) {
            array_push($lines, ...Layout::let(8, 'found', 'found.requires', [Literal::string($member)], '?;'));
        }

        return $lines;
    }

    /**
     * A request's input, when it has one, and its builder.
     *
     * @param  list<Refusal>  $refusals
     * @return list<string>
     */
    private function request(Request $request, RequestNames $names, array $refusals): array
    {
        $where = $request->key;
        $route = Docs::code($request->verb.' '.$request->path);
        $lines = $names->input === null ? [] : [...$this->input($request, $names, $names->input, $route), ''];

        $parameters = [];
        $statements = [];

        foreach ($request->pathArgs as $arg) {
            $parameter = $names->positional[$arg->name];
            $parameters[] = $parameter.': '.$this->positional($arg, $where);

            array_push($statements, ...Layout::call(4, 'request.path_arg', [Literal::string($arg->wire), self::borrowed($arg, $parameter)], '?;'));
        }

        if ($names->input !== null) {
            $parameters[] = 'input: '.$names->input;
        }

        array_push($statements, ...$this->body($request, $names));

        foreach ($request->queryArgs as $arg) {
            array_push($statements, ...$this->query($arg, $names->fields[$arg->name], $where));
        }

        foreach ($refusals as $refusal) {
            if (preg_match('/^[1-5][0-9]{2}$/D', $refusal->status) !== 1) {
                throw new Unemittable(UnemittableReason::RefusalStatus, $where, "It declares the refusal [{$refusal->type}] for [{$refusal->status}], which is not an HTTP status.");
            }

            array_push(
                $statements,
                ...Layout::let(4, $refusal->required === [] ? 'refusal' : 'mut refusal', $this->types->record($refusal->type, $where).'::refusal', [$refusal->status]),
            );

            foreach ($refusal->required as $member) {
                array_push($statements, ...Layout::call(4, 'refusal.requires', [Literal::string($member)]));
            }

            array_push($statements, ...Layout::call(4, 'request.refusal', ['refusal']));
        }

        $verb = match (strtoupper($request->verb)) {
            'GET' => 'Get',
            'POST' => 'Post',
            'PUT' => 'Put',
            'PATCH' => 'Patch',
            'DELETE' => 'Delete',
            default => throw new Unemittable(UnemittableReason::Verb, $where, "The runtime does not send the HTTP method [{$request->verb}]."),
        };

        return [
            ...$lines,
            '/// The unsent request for '.$route.'.',
            ...(count($parameters) > 7 ? ['#[allow(clippy::too_many_arguments)]'] : []),
            ...Layout::signature(0, 'pub fn '.$names->builder, $parameters, 'Result<runtime::Request, runtime::Error>'),
            ...Layout::let(4, $statements === [] ? 'request' : 'mut request', 'runtime::Request::new', ['runtime::Method::'.$verb, Literal::string($request->path)]),
            ...$statements,
            '',
            '    Ok(request)',
            '}',
        ];
    }

    /**
     * The input of a request: a field for each body argument, then for each query argument. An input with a required
     * argument has `new`, which takes those and leaves the rest unset; any other is `Default`.
     *
     * @return list<string>
     */
    private function input(Request $request, RequestNames $names, string $input, string $route): array
    {
        $where = $request->key;
        $fields = [];
        $required = [];
        $literal = [];

        foreach ([...$request->body->args, ...$request->queryArgs] as $arg) {
            $field = $names->fields[$arg->name];
            $type = $arg->name === $request->body->fileArg && $arg->type->kind === TypeKind::File
                ? TypeText::of('runtime::File')
                : $this->types->text($arg->type, "{$where} {$arg->name}");

            if ($arg->required) {
                $required[] = $field.': '.$type->inline();
                $literal[] = $field;
            } else {
                $type = TypeText::of('Option', $type);
                $literal[] = $field.': None';
            }

            array_push($fields, ...$this->described($arg), ...Layout::field(4, 'pub '.$field, $type));
        }

        $lines = [
            '/// The arguments of '.$route.' that are not in its path.',
            $required === [] ? '#[derive(Clone, Debug, Default, PartialEq)]' : '#[derive(Clone, Debug, PartialEq)]',
            Layout::line(0, "pub struct {$input} {"),
            ...$fields,
            '}',
        ];

        if ($required === []) {
            return $lines;
        }

        return [
            ...$lines,
            '',
            Layout::line(0, "impl {$input} {"),
            '    /// The input with its required arguments set and every other argument unset.',
            ...(count($required) > 7 ? ['    #[allow(clippy::too_many_arguments)]'] : []),
            ...Layout::signature(4, 'pub fn new', $required, 'Self'),
            ...Layout::literal(8, 'Self', $literal),
            '    }',
            '}',
        ];
    }

    /**
     * What an input's field says about its argument: the spec's description, and what is sent when it is left unset.
     *
     * @return list<string>
     */
    private function described(Arg $arg): array
    {
        $lines = Docs::lines(4, $arg->doc ?? ($arg->facets === [] ? null : 'Keyed by facet: '.implode(', ', $arg->facets).'.'));

        // A list or a family that is unset sends nothing in a query or a multipart body, whatever its unset value.
        $sent = ! $arg->required && $arg->unset !== null
            && ($arg->unset !== [] || $arg->location === ArgLocation::Body);

        if ($sent) {
            array_push($lines, ...[...($lines === [] ? [] : ['    ///']), '    /// Sent as '.Docs::code(self::json($arg->unset)).' when unset.']);
        }

        return $lines;
    }

    /**
     * The statements that fill the body.
     *
     * @return list<string>
     */
    private function body(Request $request, RequestNames $names): array
    {
        $where = $request->key;
        $body = $request->body;
        $paths = array_column($request->pathArgs, null, 'name');
        $args = array_column($body->args, null, 'name');
        $sent = [];
        $lines = [];

        if ($body->kind === BodyKind::Collapsed) {
            $arg = $body->args[0] ?? null;

            if ($arg === null || count($body->args) !== 1 || $body->members !== []) {
                throw new Unemittable(UnemittableReason::ArgumentHasNoHelper, $where, 'A collapsed body is one argument and no member.');
            }

            $value = '&input.'.$names->fields[$arg->name];
            $sent[$arg->name] = true;

            array_push($lines, ...match (true) {
                $arg->required => Layout::call(4, 'request.payload', [$value], '?;'),
                $arg->unset !== null => Layout::call(4, 'request.payload_or_json', [$value, Literal::string(self::json($arg->unset, true))], '?;'),
                default => throw $this->helpless($where, $arg, 'whole body'),
            });
        }

        if ($body->kind === BodyKind::Json && $body->members === []) {
            throw new Unemittable(UnemittableReason::EmptyJsonBody, $where, 'Its JSON body has no member.');
        }

        foreach ($body->kind === BodyKind::Json || $body->kind === BodyKind::Multipart ? $body->members : [] as $member) {
            $wire = Literal::string($member->wire);
            $json = $body->kind === BodyKind::Json;

            if ($member->echo) {
                $path = $paths[$member->arg] ?? throw new Unemittable(UnemittableReason::ArgumentHasNoHelper, $where, "Its body member [{$member->wire}] sends the path argument [{$member->arg}] again, and the request has no such path argument.");
                $value = self::borrowed($path, $names->positional[$path->name]);

                array_push($lines, ...($json ? Layout::call(4, 'request.member', [$wire, $value], '?;') : Layout::call(4, 'request.part', [$wire, $value])));

                continue;
            }

            $arg = $args[$member->arg] ?? throw new Unemittable(UnemittableReason::ArgumentHasNoHelper, $where, "Its body member [{$member->wire}] is supplied by [{$member->arg}], which is not an argument of the body.");
            $field = $names->fields[$arg->name];
            $sent[$arg->name] = true;

            array_push($lines, ...($json ? $this->member($arg, $wire, $field) : $this->part($arg, $wire, $field, $arg->name === $body->fileArg, $where)));
        }

        foreach ($body->args as $arg) {
            if (! isset($sent[$arg->name])) {
                throw new Unemittable(UnemittableReason::ArgumentHasNoHelper, $where, "Nothing in its body sends the argument [{$arg->name}].");
            }
        }

        return $lines;
    }

    /**
     * One member of a JSON body. An unset argument sends its unset value, so every member is always sent.
     *
     * @return list<string>
     */
    private function member(Arg $arg, string $wire, string $field): array
    {
        $value = '&input.'.$field;

        if ($arg->required || $arg->unset === null) {
            return Layout::call(4, 'request.member', [$wire, $value], '?;');
        }

        $constant = $this->constant($arg->type, $arg->unset);

        return $constant === null
            ? Layout::call(4, 'request.member_or_json', [$wire, $value, Literal::string(self::json($arg->unset, true))], '?;')
            : Layout::call(4, 'request.member_or', [$wire, $value, self::reference($arg->type, $constant)], '?;');
    }

    /**
     * One part of a multipart body.
     *
     * @return list<string>
     */
    private function part(Arg $arg, string $wire, string $field, bool $file, string $where): array
    {
        $type = $arg->type;
        $value = '&input.'.$field;
        $nothing = $arg->unset === null || $arg->unset === [];

        if ($file) {
            return $type->kind === TypeKind::File && $arg->required
                ? Layout::call(4, 'request.file', [$wire, 'input.'.$field])
                : throw $this->helpless($where, $arg, 'file of a multipart body');
        }

        if ($type->kind->isScalar()) {
            $constant = $this->constant($type, $arg->unset);

            return match (true) {
                $arg->required => Layout::call(4, 'request.part', [$wire, $value]),
                $arg->unset === null => Layout::call(4, 'request.part_opt', [$wire, $value]),
                $constant !== null => Layout::call(4, 'request.part_or', [$wire, $value, self::reference($type, $constant)]),
                default => throw $this->helpless($where, $arg, 'part of a multipart body'),
            };
        }

        $element = $type->kind === TypeKind::ListOf ? $type->inner?->kind : null;

        // A list of booleans is left out: PHP sends `false` as an empty part, which no caller could mean.
        if (in_array($element, [TypeKind::String, TypeKind::Uuid, TypeKind::Int, TypeKind::Float, TypeKind::Enum], true)) {
            return match (true) {
                $arg->required => Layout::call(4, 'request.part_list', [$wire, $value]),
                $nothing => Layout::call(4, 'request.part_list_opt', [$wire, $value]),
                default => throw $this->helpless($where, $arg, 'part of a multipart body'),
            };
        }

        if ($element === TypeKind::Json) {
            return match (true) {
                $arg->required => Layout::call(4, 'request.part_values', [$wire, $value], '?;'),
                $nothing => Layout::call(4, 'request.part_values_opt', [$wire, $value], '?;'),
                default => throw $this->helpless($where, $arg, 'part of a multipart body'),
            };
        }

        throw $this->helpless($where, $arg, 'part of a multipart body');
    }

    /**
     * One query argument: a scalar, a list of scalars, or a bracketed family of strings.
     *
     * @return list<string>
     */
    private function query(Arg $arg, string $field, string $where): array
    {
        $type = $arg->type;
        $wire = Literal::string($arg->wire);
        $value = '&input.'.$field;
        $nothing = $arg->unset === null || $arg->unset === [];

        if ($arg->location === ArgLocation::QueryFamily) {
            return match (true) {
                $type->kind !== TypeKind::MapOf || $type->inner?->kind !== TypeKind::String => throw $this->helpless($where, $arg, 'query family'),
                $arg->required => Layout::call(4, 'request.query_family', [$wire, $value]),
                $nothing => Layout::call(4, 'request.query_family_opt', [$wire, $value]),
                default => throw $this->helpless($where, $arg, 'query family'),
            };
        }

        if ($type->kind === TypeKind::ListOf && $type->inner?->kind->isScalar() === true) {
            return match (true) {
                $arg->required => Layout::call(4, 'request.query_list', [$wire, $value]),
                $nothing => Layout::call(4, 'request.query_list_opt', [$wire, $value]),
                default => throw $this->helpless($where, $arg, 'query argument'),
            };
        }

        if ($type->kind->isScalar()) {
            $constant = $this->constant($type, $arg->unset);

            return match (true) {
                $arg->required => Layout::call(4, 'request.query', [$wire, $value]),
                $arg->unset === null => Layout::call(4, 'request.query_opt', [$wire, $value]),
                $constant !== null => Layout::call(4, 'request.query_or', [$wire, $value, self::reference($type, $constant)]),
                default => throw $this->helpless($where, $arg, 'query argument'),
            };
        }

        throw $this->helpless($where, $arg, 'query argument');
    }

    /** The type of a path argument as a parameter: strings and enums are borrowed, an int is passed. */
    private function positional(Arg $arg, string $where): string
    {
        return match ($arg->type->kind) {
            TypeKind::String, TypeKind::Uuid => '&str',
            TypeKind::Int => 'i64',
            TypeKind::Enum => '&'.$this->types->enum((string) $arg->type->name, $where),
            default => throw $this->helpless($where, $arg, 'path argument'),
        };
    }

    /** A path argument's parameter as the reference a helper takes. */
    private static function borrowed(Arg $arg, string $parameter): string
    {
        return $arg->type->kind === TypeKind::Int ? '&'.$parameter : $parameter;
    }

    /** A constant as the reference a helper takes for a default. A string literal is one already. */
    private static function reference(SurfaceType $type, string $constant): string
    {
        return $type->kind === TypeKind::String || $type->kind === TypeKind::Uuid ? $constant : '&'.$constant;
    }

    /**
     * A value as a constant of a scalar type: a literal, or the variant of a declared case. Null when the value is
     * not one of the type's.
     */
    private function constant(SurfaceType $type, mixed $value): ?string
    {
        return match (true) {
            ($type->kind === TypeKind::String || $type->kind === TypeKind::Uuid) && is_string($value) => Literal::string($value),
            $type->kind === TypeKind::Int && is_int($value) => Literal::int($value),
            $type->kind === TypeKind::Float && (is_int($value) || is_float($value)) => Literal::float($value),
            $type->kind === TypeKind::Bool && is_bool($value) => Literal::bool($value),
            $type->kind === TypeKind::Enum && (is_int($value) || is_string($value)) => $this->variant((string) $type->name, $value),
            default => null,
        };
    }

    private function variant(string $enum, int|string $case): ?string
    {
        $declared = $this->surface->enum($enum);

        return $declared !== null && in_array($case, $declared->cases, true)
            ? $this->types->enum($enum).'::'.Names::variant((string) $case)
            : null;
    }

    private function helpless(string $where, Arg $arg, string $as): Unemittable
    {
        $unset = $arg->required ? 'required' : 'unset value '.self::json($arg->unset);

        return new Unemittable(
            UnemittableReason::ArgumentHasNoHelper,
            $where,
            "The runtime has no helper that sends the argument [{$arg->name}] ({$arg->type->describe()}, {$unset}) as a {$as}.",
        );
    }

    /** A value as JSON: readable in a doc line, or ASCII where it becomes a Rust literal. */
    private static function json(mixed $value, bool $ascii = false): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR | ($ascii ? 0 : JSON_UNESCAPED_UNICODE));
    }
}
