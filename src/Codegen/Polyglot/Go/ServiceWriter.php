<?php

namespace Splicewire\Beam\Codegen\Polyglot\Go;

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
 * `api/<domain>_service.go`: one service.
 *
 * The file holds the service with a method for each method of the surface, and for each request an input (when
 * anything but its path can be passed) and a public builder that returns the request unsent (contract sections 3 and
 * 6). A method is its builder, a send and a decode, so the wire is written once for each request however many methods
 * send it.
 *
 * Every statement is one call with plain arguments. The runtime has a helper for each way an argument travels, and an
 * argument no helper sends stops generation by name.
 */
final class ServiceWriter
{
    private TypeMapper $types;

    /**
     * @param  string  $module  the module path the client is published under
     */
    public function __construct(private readonly Surface $surface, private readonly string $module) {}

    public function file(Service $service, Scope $scope): string
    {
        $this->types = new TypeMapper;

        $domain = $service->domain;
        $where = "service {$domain}";
        $type = Names::service($domain, $where);
        $names = $this->names($service);

        $scope->claim($type, "the service [{$domain}]", $where, 'It would be the Go struct');

        foreach ($service->requests() as $request) {
            $of = $names[$request->key];

            $scope->claim($of->builder, "the builder of [{$request->key}]", $request->key, 'Its builder would be the Go function');

            if ($of->input !== null) {
                $scope->claim($of->input, "the input of [{$request->key}]", $request->key, 'Its input would be the Go struct');
            }
        }

        $body = [
            ...Docs::lines(0, "{$type} is the {$domain} service. Reach it with Client.".Names::exported($domain, $where).'.'),
            "type {$type} struct {",
            "\tclient *runtime.Client",
            '}',
        ];

        $written = [];

        foreach ($service->methods as $method) {
            $at = "{$domain}.{$method->name}";
            $name = Names::method($method->name, $at);

            if (isset($written[$name])) {
                throw new Unemittable(UnemittableReason::NameTwice, $at, "It would be the Go method [{$name}], which the method [{$written[$name]}] already is.");
            }

            $written[$name] = $method->name;

            array_push($body, '', ...$this->method($method, $type, $name, $names[$method->request->key], $at));
        }

        foreach ($service->requests() as $request) {
            array_push($body, '', ...$this->request($request, $names[$request->key], $this->refusals($service, $request)));
        }

        return Source::file($this->module, ['context', ...($this->types->usesJson() ? ['encoding/json'] : [])], true, $body);
    }

    /**
     * The Go names of every request of a service, which is what a table of its requests calls them by.
     *
     * @return array<string, RequestNames> by request key
     */
    public function requests(Service $service): array
    {
        return $this->names($service);
    }

    /**
     * @return array<string, RequestNames> by request key
     */
    private function names(Service $service): array
    {
        $names = [];
        $builders = [];

        foreach ($service->requests() as $request) {
            $where = $request->key;
            $builder = Names::builder($service->domain, $request->name, $where);

            if (isset($builders[$builder])) {
                throw new Unemittable(UnemittableReason::NameTwice, $where, "Its builder would be the Go function [{$builder}], which is the builder of [{$builders[$builder]}].");
            }

            $builders[$builder] = $request->key;

            // An input is named from the same words as its builder, so two inputs of a service differ where their
            // builders do.
            $input = $request->hasInput() ? Names::input($service->domain, $request->name, $where) : null;

            $positional = [];

            foreach ($request->pathArgs as $arg) {
                $parameter = Names::positional($arg->name, $where);

                if (in_array($parameter, $positional, true)) {
                    throw new Unemittable(UnemittableReason::NameTwice, $where, "Its path argument [{$arg->name}] would be the Go parameter [{$parameter}], which another of its path arguments already is.");
                }

                $positional[$arg->name] = $parameter;
            }

            $fields = [];

            foreach ([...$request->body->args, ...$request->queryArgs] as $arg) {
                $field = Names::exported($arg->name, $where);

                if (in_array($field, $fields, true)) {
                    throw new Unemittable(UnemittableReason::NameTwice, $where, "Its argument [{$arg->name}] would be the Go field [{$field}], which another of its arguments already is.");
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
     * One method: what it fixes, then its request sent, then the answer as what the method returns.
     *
     * @return list<string>
     */
    private function method(Method $method, string $service, string $name, RequestNames $names, string $where): array
    {
        $request = $method->request;
        [$returns, $zero] = $this->returned($method, $where);

        $pass = $names->positional;
        $binds = [];
        $notes = [];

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
                $notes[] = "Fixes {$names->positional[$argument]} to ".self::json($value).'.';
                $pass[$argument] = $constant;

                continue;
            }

            $field = $names->fields[$argument];
            $notes[] = "Fixes {$field} to ".self::json($value).'.';

            $bind = $arg->required
                ? 'runtime.BindRequired('.Literal::string($field).", input.{$field}, {$constant})"
                : 'runtime.Bind('.Literal::string($field).", &input.{$field}, {$constant})";

            array_push($binds, "\tif err := {$bind}; err != nil {", "\t\treturn {$zero}, err", "\t}");
        }

        $parameters = ['ctx context.Context'];

        foreach ($request->pathArgs as $arg) {
            if (! array_key_exists($arg->name, $method->binds)) {
                $parameters[] = $names->positional[$arg->name].' '.$this->positional($arg, $where);
            }
        }

        if ($names->input !== null) {
            $parameters[] = "input {$names->input}";
        }

        $built = $names->builder.'('.implode(', ', [...array_values($pass), ...($names->input === null ? [] : ['input'])]).')';
        $send = "s.client.Do(ctx, {$built})";

        return [
            ...Docs::lines(0, $method->doc, implode("\n", ["Sends {$request->verb} {$request->path}.", ...$notes])),
            "func (s *{$service}) {$name}(".implode(', ', $parameters).") ({$returns}, error) {",
            ...$binds,
            ...$this->answer($method, $send, $zero, $where),
            '}',
        ];
    }

    /**
     * What a method returns beside its error, and the value it returns with one.
     *
     * @return array{0: string, 1: string}
     */
    private function returned(Method $method, string $where): array
    {
        return match ($method->returns->kind) {
            ReturnsKind::Raw => ['*runtime.Response', 'nil'],
            ReturnsKind::Record => [$this->record($method, $where), $this->record($method, $where).'{}'],
            ReturnsKind::RecordList => ['[]'.$this->record($method, $where), 'nil'],
            ReturnsKind::Json => [$this->types->raw(), 'nil'],
            ReturnsKind::String => ['string', '""'],
        };
    }

    private function record(Method $method, string $where): string
    {
        if ($method->returns->type === null) {
            throw new Unemittable(UnemittableReason::TypeHasNoGoForm, $where, 'It returns a record and does not name one.');
        }

        return $this->types->record($method->returns->type, $where);
    }

    /**
     * The statements that send a method's request and read what it returns from the answer.
     *
     * @return list<string>
     */
    private function answer(Method $method, string $send, string $zero, string $where): array
    {
        $kind = $method->returns->kind;

        if ($kind === ReturnsKind::Raw) {
            return ["\treturn {$send}"];
        }

        $failed = ["\tif err != nil {", "\t\treturn {$zero}, err", "\t}"];
        $lines = ["\tresponse, err := {$send}", ...$failed];

        if ($kind === ReturnsKind::Record || $kind === ReturnsKind::RecordList) {
            $decode = $kind === ReturnsKind::Record ? 'Data' : 'DataList';

            return [...$lines, "\treturn runtime.{$decode}[".$this->record($method, $where).'](response)'];
        }

        $find = $method->returns->path === null ? 'Find()' : 'FindAt('.Literal::string($method->returns->path).')';

        array_push($lines, "\tfound, err := response.{$find}", ...$failed);

        foreach ($method->returns->required as $member) {
            array_push($lines, "\tfound, err = found.Requires(".Literal::string($member).')', ...$failed);
        }

        return [...$lines, $kind === ReturnsKind::Json ? "\treturn found.JSON(), nil" : "\treturn found.Text()"];
    }

    /**
     * One request: its input, when it has one, and the builder that returns it unsent.
     *
     * @param  list<Refusal>  $refusals
     * @return list<string>
     */
    private function request(Request $request, RequestNames $names, array $refusals): array
    {
        $where = $request->key;

        $verb = match (strtoupper($request->verb)) {
            'GET' => 'MethodGet',
            'POST' => 'MethodPost',
            'PUT' => 'MethodPut',
            'PATCH' => 'MethodPatch',
            'DELETE' => 'MethodDelete',
            default => throw new Unemittable(UnemittableReason::Verb, $where, "The runtime does not send the HTTP method [{$request->verb}]."),
        };

        $input = $names->input === null ? [] : [...$this->input($request, $names), ''];
        $parameters = [];
        $statements = [];

        foreach ($request->pathArgs as $arg) {
            $parameter = $names->positional[$arg->name];
            $parameters[] = $parameter.' '.$this->positional($arg, $where);
            $statements[] = "\truntime.PathArg(request, ".Literal::string($arg->wire).", {$parameter})";
        }

        if ($names->input !== null) {
            $parameters[] = "input {$names->input}";
        }

        array_push($statements, ...$this->body($request, $names));

        foreach ($request->queryArgs as $arg) {
            $statements[] = $this->query($arg, $names->fields[$arg->name], $where);
        }

        foreach ($refusals as $refusal) {
            if (preg_match('/^[1-5][0-9]{2}$/D', $refusal->status) !== 1) {
                throw new Unemittable(UnemittableReason::RefusalStatus, $where, "It declares the refusal [{$refusal->type}] for [{$refusal->status}], which is not an HTTP status.");
            }

            $members = implode('', array_map(static fn (string $member): string => ', '.Literal::string($member), $refusal->required));
            $statements[] = "\trequest.Refusal(runtime.RefusalOf[".$this->types->record($refusal->type, $where)."]({$refusal->status}{$members}))";
        }

        $new = "runtime.NewRequest(runtime.{$verb}, ".Literal::string($request->path).')';

        return [
            ...$input,
            ...Docs::lines(0, "{$names->builder} is the unsent request for {$request->verb} {$request->path}. Send it with Client.Do."),
            "func {$names->builder}(".implode(', ', $parameters).') *runtime.Request {',
            ...($statements === [] ? ["\treturn {$new}"] : ["\trequest := {$new}", ...$statements, "\treturn request"]),
            '}',
        ];
    }

    /**
     * The input of a request: a field for each argument that is not in its path.
     *
     * @return list<string>
     */
    private function input(Request $request, RequestNames $names): array
    {
        $where = $request->key;
        $fields = [];

        // A file has a Go form only as the file of an upload: anywhere else its type stops generation.
        $upload = $request->body->kind === BodyKind::Multipart ? $request->body->fileArg : null;

        foreach ([...$request->body->args, ...$request->queryArgs] as $arg) {
            $file = $upload !== null && $arg->name === $upload && $arg->type->kind === TypeKind::File;
            $pointer = ! $arg->required && ! TypeMapper::nilable($arg->type);

            $type = $file ? 'runtime.File' : ($pointer ? '*' : '').$this->types->text($arg->type, "{$where} {$arg->name}", true);

            $fields[] = [$names->fields[$arg->name], $type, null, $this->described($arg)];
        }

        return [
            ...Docs::lines(0, "{$names->input} holds the arguments of {$request->verb} {$request->path} that are not in its path."),
            "type {$names->input} struct {",
            ...Fields::lines(1, $fields),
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
        // A list or a family that is unset sends nothing in a query or a multipart body, whatever its unset value.
        $sent = ! $arg->required && $arg->unset !== null
            && ($arg->unset !== [] || $arg->location === ArgLocation::Body);

        return Docs::lines(
            1,
            $arg->doc ?? ($arg->facets === [] ? null : 'Keyed by facet: '.implode(', ', $arg->facets).'.'),
            $sent ? 'Sent as '.self::json($arg->unset).' when unset.' : null,
        );
    }

    /**
     * The statements that fill a request's body.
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

            $value = 'input.'.$names->fields[$arg->name];
            $empty = self::empty($arg);
            $sent[$arg->name] = true;

            $lines[] = match (true) {
                $empty !== null => "\trequest.PayloadOrJSON({$value}, {$empty})",
                $arg->required => "\trequest.Payload({$value})",
                $arg->unset !== null => "\trequest.PayloadOrJSON({$value}, ".$this->unset($arg, $where, 'whole body').')',
                default => throw $this->helpless($where, $arg, 'whole body'),
            };
        }

        if ($body->kind === BodyKind::Json && $body->members === []) {
            throw new Unemittable(UnemittableReason::EmptyJsonBody, $where, 'Its JSON body has no member.');
        }

        foreach ($body->kind === BodyKind::Json || $body->kind === BodyKind::Multipart ? $body->members : [] as $member) {
            $wire = Literal::string($member->wire);
            $json = $body->kind === BodyKind::Json;

            if ($member->echo) {
                $path = $paths[$member->arg] ?? throw new Unemittable(UnemittableReason::ArgumentHasNoHelper, $where, "Its body member [{$member->wire}] sends the path argument [{$member->arg}] again, and the request has no such path argument.");
                $parameter = $names->positional[$path->name];

                $lines[] = $json ? "\trequest.Member({$wire}, {$parameter})" : "\truntime.Part(request, {$wire}, {$parameter})";

                continue;
            }

            $arg = $args[$member->arg] ?? throw new Unemittable(UnemittableReason::ArgumentHasNoHelper, $where, "Its body member [{$member->wire}] is supplied by [{$member->arg}], which is not an argument of the body.");
            $field = $names->fields[$arg->name];
            $sent[$arg->name] = true;

            $lines[] = $json ? $this->member($arg, $wire, $field, $where) : $this->part($arg, $wire, $field, $arg->name === $body->fileArg, $where);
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
     */
    private function member(Arg $arg, string $wire, string $field, string $where): string
    {
        $empty = self::empty($arg);

        if ($empty !== null) {
            return "\trequest.MemberOrJSON({$wire}, input.{$field}, {$empty})";
        }

        if ($arg->required || $arg->unset === null) {
            return "\trequest.Member({$wire}, input.{$field})";
        }

        $constant = $this->constant($arg->type, $arg->unset);

        return $constant === null
            ? "\trequest.MemberOrJSON({$wire}, input.{$field}, ".$this->unset($arg, $where, 'member of a JSON body').')'
            : "\trequest.MemberOr({$wire}, input.{$field}, {$constant})";
    }

    /**
     * What a required list or map is sent as when the caller left it `nil`: the empty one, as a literal of its JSON.
     * Go has no other way to say a list was not given, and the API is not sent `null` for an argument it requires.
     */
    private static function empty(Arg $arg): ?string
    {
        return match (true) {
            ! $arg->required => null,
            $arg->type->kind === TypeKind::ListOf => Literal::string('[]'),
            $arg->type->kind === TypeKind::MapOf => Literal::string('{}'),
            default => null,
        };
    }

    /**
     * One part of a multipart body: the file, a scalar, a list of scalars, or a list of values sent as JSON.
     */
    private function part(Arg $arg, string $wire, string $field, bool $file, string $where): string
    {
        $type = $arg->type;
        $value = "input.{$field}";
        $nothing = $arg->unset === null || $arg->unset === [];

        if ($file) {
            return $type->kind === TypeKind::File && $arg->required
                ? "\trequest.File({$wire}, {$value})"
                : throw $this->helpless($where, $arg, 'file of a multipart body');
        }

        if ($type->kind->isScalar()) {
            $constant = $this->constant($type, $arg->unset);

            return match (true) {
                $arg->required => "\truntime.Part(request, {$wire}, {$value})",
                $arg->unset === null => "\truntime.PartOpt(request, {$wire}, {$value})",
                $constant !== null => "\truntime.PartOr(request, {$wire}, {$value}, {$constant})",
                default => throw $this->helpless($where, $arg, 'part of a multipart body'),
            };
        }

        $element = $type->kind === TypeKind::ListOf ? $type->inner?->kind : null;

        // A list of booleans is left out: PHP sends `false` as an empty part, which no caller could mean.
        if (in_array($element, [TypeKind::String, TypeKind::Uuid, TypeKind::Int, TypeKind::Float, TypeKind::Enum], true)) {
            return $arg->required || $nothing
                ? "\truntime.PartList(request, {$wire}, {$value})"
                : throw $this->helpless($where, $arg, 'part of a multipart body');
        }

        if ($element === TypeKind::Json) {
            return $arg->required || $nothing
                ? "\trequest.PartValues({$wire}, {$value})"
                : throw $this->helpless($where, $arg, 'part of a multipart body');
        }

        throw $this->helpless($where, $arg, 'part of a multipart body');
    }

    /**
     * One query argument: a scalar, a list of scalars, or a bracketed family of strings.
     */
    private function query(Arg $arg, string $field, string $where): string
    {
        $type = $arg->type;
        $wire = Literal::string($arg->wire);
        $value = "input.{$field}";
        $nothing = $arg->unset === null || $arg->unset === [];

        if ($arg->location === ArgLocation::QueryFamily) {
            return match (true) {
                $type->kind !== TypeKind::MapOf || $type->inner?->kind !== TypeKind::String => throw $this->helpless($where, $arg, 'query family'),
                $arg->required, $nothing => "\trequest.QueryFamily({$wire}, {$value})",
                default => throw $this->helpless($where, $arg, 'query family'),
            };
        }

        if ($type->kind === TypeKind::ListOf && $type->inner?->kind->isScalar() === true) {
            return $arg->required || $nothing
                ? "\truntime.QueryList(request, {$wire}, {$value})"
                : throw $this->helpless($where, $arg, 'query argument');
        }

        if ($type->kind->isScalar()) {
            $constant = $this->constant($type, $arg->unset);

            return match (true) {
                $arg->required => "\truntime.Query(request, {$wire}, {$value})",
                $arg->unset === null => "\truntime.QueryOpt(request, {$wire}, {$value})",
                $constant !== null => "\truntime.QueryOr(request, {$wire}, {$value}, {$constant})",
                default => throw $this->helpless($where, $arg, 'query argument'),
            };
        }

        throw $this->helpless($where, $arg, 'query argument');
    }

    /** The type of a path argument, which is passed by position. */
    private function positional(Arg $arg, string $where): string
    {
        return match ($arg->type->kind) {
            TypeKind::String, TypeKind::Uuid => 'string',
            TypeKind::Int => 'int64',
            TypeKind::Enum => $this->types->enum((string) $arg->type->name, $where),
            default => throw $this->helpless($where, $arg, 'path argument'),
        };
    }

    /**
     * A value as a constant of a scalar type: a literal, or the constant of a declared case. Null when the value is
     * not one of the type's, or is one no literal holds as it is: a string that is not UTF-8, a number that is not
     * finite.
     */
    private function constant(SurfaceType $type, mixed $value): ?string
    {
        return match (true) {
            ($type->kind === TypeKind::String || $type->kind === TypeKind::Uuid) && is_string($value) => mb_check_encoding($value, 'UTF-8') ? Literal::string($value) : null,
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

        return $declared !== null && in_array($case, $declared->cases, true) ? Names::constant(Names::exported($enum), $case) : null;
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

    /**
     * The JSON an unset argument is sent as, as a Go string literal. A value JSON has no form for, such as NaN or a
     * string that is not UTF-8, has no helper: sending something near it would be another request.
     */
    private function unset(Arg $arg, string $where, string $as): string
    {
        $json = json_encode($arg->unset, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

        return is_string($json) ? Literal::string($json) : throw $this->helpless($where, $arg, $as);
    }

    /**
     * A value as JSON, to be read in a doc line or a refusal. A value JSON has no form for is written as near as it
     * can be, because this text is never sent.
     */
    private static function json(mixed $value): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE;
        $json = json_encode($value, $flags);

        return match (true) {
            is_string($json) => $json,
            is_float($value) => (string) $value,
            default => (string) json_encode($value, $flags | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
        };
    }
}
