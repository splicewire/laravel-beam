<?php

namespace Splicewire\Beam\Codegen\Polyglot\Parity;

use PhpParser\ConstExprEvaluationException;
use PhpParser\ConstExprEvaluator;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/**
 * Reads a generated PHP client back into facts: for each request class its verb, endpoint, constructor, body and
 * query; for each resource class the requests its methods send and with which arguments.
 *
 * It reads the code the generator wrote, never the options the generator was given, so a comparison against it
 * cannot agree with a surface merely because both were handed the same hint. A shape it does not know stops it
 * ({@see UnreadablePhpClient}); it never skips one.
 *
 * Read whole, statement by statement and expression by expression, so that PHP which sends something else cannot
 * give the same facts: `defaultQuery()`, the parts of a multipart `defaultBody()`, the constructor call of a raw
 * method, and the call a typed method or an alias forwards with. What a typed method then makes of the response is
 * read by the calls it holds ({@see self::typed()}), not statement by statement.
 *
 * @phpstan-import-type PhpParam from PhpClient
 * @phpstan-import-type PhpMember from PhpClient
 * @phpstan-import-type PhpRequest from PhpClient
 * @phpstan-import-type PhpArgument from PhpClient
 * @phpstan-import-type PhpProjection from PhpClient
 * @phpstan-import-type PhpMethod from PhpClient
 */
final class PhpClientReader
{
    private const REQUEST = 'Saloon\Http\Request';

    private const JSON_BODY = 'Saloon\Traits\Body\HasJsonBody';

    private const MULTIPART_BODY = 'Saloon\Traits\Body\HasMultipartBody';

    private const MULTIPART_VALUE = 'Saloon\Data\MultipartValue';

    private Parser $parser;

    private NodeFinder $finder;

    private ConstExprEvaluator $evaluator;

    private string $file = '';

    private function __construct()
    {
        $this->parser = (new ParserFactory)->createForNewestSupportedVersion();
        $this->finder = new NodeFinder;
        $this->evaluator = new ConstExprEvaluator;
    }

    /**
     * @param  array<string, string>  $files  path to PHP source, relative to the client root (`Requests/<Domain>/<Class>.php`, `Resource/<Domain>.php`); other files are not read
     *
     * @throws UnreadablePhpClient
     */
    public static function read(array $files): PhpClient
    {
        $reader = new self;
        $requests = [];
        $aliases = [];
        foreach ($files as $path => $source) {
            if (preg_match('#^Requests/(\w+)/(\w+)\.php$#', $path, $m) !== 1) {
                continue;
            }
            $reader->file = $path;
            $class = $reader->classIn($source);
            $parent = $class->extends?->toString() ?? '';
            if ($parent === self::REQUEST) {
                $requests["{$m[1]}/{$m[2]}"] = $reader->request($class);
            } else {
                $aliases["{$m[1]}/{$m[2]}"] = self::identity($parent);
            }
        }
        foreach ($aliases as $alias => $target) {
            if (! isset($requests[$target])) {
                throw new UnreadablePhpClient("Requests/{$alias}.php", "It extends [{$target}], which is not a request class of the client.");
            }
        }

        $methods = [];
        foreach ($files as $path => $source) {
            if (preg_match('#^Resource/(\w+)\.php$#', $path, $m) !== 1) {
                continue;
            }
            $reader->file = $path;
            $methods[$m[1]] = $reader->resource($reader->classIn($source), $requests, $aliases);
        }

        return new PhpClient($requests, $aliases, $methods);
    }

    private function classIn(string $source): Stmt\Class_
    {
        try {
            $statements = $this->parser->parse($source) ?? [];
        } catch (Error $error) {
            $this->unreadable('It does not parse: '.$error->getMessage());
        }
        $traverser = new NodeTraverser(new NameResolver);
        $class = $this->finder->findFirstInstanceOf($traverser->traverse($statements), Stmt\Class_::class);
        if (! $class instanceof Stmt\Class_) {
            $this->unreadable('It declares no class.');
        }

        return $class;
    }

    /**
     * @return PhpRequest
     */
    private function request(Stmt\Class_ $class): array
    {
        $verb = $class->getProperty('method')?->props[0]->default;
        if (! $verb instanceof Expr\ClassConstFetch || ! $verb->name instanceof Node\Identifier) {
            $this->unreadable('Its $method is not a Method constant.');
        }

        $params = [];
        foreach ($class->getMethod('__construct')->params ?? [] as $param) {
            $params[] = $this->param($param);
        }

        $endpoint = $this->returned($class, 'resolveEndpoint');
        if ($endpoint instanceof Scalar\String_) {
            $path = $endpoint->value;
        } elseif ($endpoint instanceof Scalar\InterpolatedString) {
            $path = '';
            foreach ($endpoint->parts as $part) {
                $path .= $part instanceof Node\InterpolatedStringPart ? $part->value : '{'.$this->accessor($part, 'an endpoint segment').'}';
            }
        } else {
            $this->unreadable('resolveEndpoint() returns something other than a string.');
        }

        $traits = [];
        foreach ($class->getTraitUses() as $use) {
            foreach ($use->traits as $trait) {
                $traits[] = $trait->toString();
            }
        }
        $multipart = in_array(self::MULTIPART_BODY, $traits, true);
        $body = 'none';
        $members = [];
        $collapsed = null;
        if ($multipart || in_array(self::JSON_BODY, $traits, true)) {
            $returned = $this->returned($class, 'defaultBody');
            if ($returned instanceof Expr\Array_) {
                $body = $multipart ? 'multipart' : 'json';
                foreach ($returned->items as $item) {
                    $members[] = $multipart ? $this->part($item) : $this->member($item);
                }
            } elseif (! $multipart) {
                $body = 'collapsed';
                $collapsed = $this->accessor($returned, 'the body');
            } else {
                $this->unreadable('defaultBody() of a multipart request returns something other than a list of parts.');
            }
        } elseif ($class->getMethod('defaultBody') !== null) {
            $this->unreadable('It has a defaultBody() and no body trait.');
        }

        [$query, $families] = $this->query($class->getMethod('defaultQuery'));

        return [
            'verb' => $verb->name->toString(), 'path' => $path, 'params' => $params, 'body' => $body,
            'members' => $members, 'collapsed' => $collapsed, 'query' => $query, 'families' => $families,
        ];
    }

    /**
     * @return PhpParam
     */
    private function param(Node\Param $param): array
    {
        $type = $param->type;
        $typeName = match (true) {
            $type instanceof Node\NullableType => '?'.$type->type->toString(),
            $type instanceof Node\Identifier, $type instanceof Node\Name => $type->toString(),
            default => $this->unreadable('A parameter has no simple type.'),
        };
        if (! $param->var instanceof Expr\Variable || ! is_string($param->var->name)) {
            $this->unreadable('A parameter has no plain name.');
        }
        if ($param->byRef || $param->variadic) {
            $this->unreadable("The parameter [{$param->var->name}] is taken by reference or gathers the rest.");
        }

        return [
            'name' => $param->var->name,
            'type' => $typeName,
            'hasDefault' => $param->default !== null,
            'default' => $param->default === null ? null : $this->constant($param->default),
        ];
    }

    /**
     * A member of a JSON body: `'wire' => $this->accessor`.
     *
     * @return PhpMember
     */
    private function member(Node\ArrayItem $item): array
    {
        if ($item->unpack || ! $item->key instanceof Scalar\String_) {
            $this->unreadable('A member of a JSON body is not a string key with a property.');
        }

        return ['wire' => $item->key->value, 'accessor' => $this->accessor($item->value, "the body member [{$item->key->value}]"), 'part' => 'value', 'bool' => false];
    }

    /**
     * A part of a multipart body, in one of the three forms the generator writes, each read whole: the file
     * (`new MultipartValue(name: 'wire', value: $this->x, filename: $this->fileName)`), a list
     * (`...array_map(fn ($value) => new MultipartValue(name: 'wire', value: $value), $this->x)`) or a scalar left out
     * when null (`...($this->x === null ? [] : [new MultipartValue(name: 'wire', value: $this->x)])`).
     *
     * @return PhpMember
     */
    private function part(Node\ArrayItem $item): array
    {
        $value = $item->value;
        if ($item->key !== null || $item->byRef) {
            $this->unreadable('A multipart part is in none of the three forms the generator writes.');
        }

        if (! $item->unpack && $value instanceof Expr\New_) {
            $part = $this->multipartValue($value);
            if (! isset($part['filename']) || $this->accessor($part['filename'], 'a file name') !== 'fileName') {
                $this->unreadable("The part [{$part['name']}] is always sent and is not the file.");
            }

            return ['wire' => $part['name'], 'accessor' => $this->accessor($part['value'], "the part [{$part['name']}]"), 'part' => 'file', 'bool' => false];
        }

        if ($item->unpack && $value instanceof Expr\FuncCall && $value->name instanceof Node\Name && $value->name->toString() === 'array_map') {
            $arguments = self::positional($value->args) ?? [];
            $each = $arguments[0] ?? null;
            if (count($arguments) !== 2 || ! $each instanceof Expr\ArrowFunction || ! $each->expr instanceof Expr\New_) {
                $this->unreadable('A list part is not one MultipartValue for each element.');
            }
            $part = $this->multipartValue($each->expr);
            $element = self::callbackParameter($each);
            if ($element === null || isset($part['filename']) || ! self::isVariable($part['value'], $element)) {
                $this->unreadable("The list part [{$part['name']}] does not send each element as it is.");
            }

            return ['wire' => $part['name'], 'accessor' => $this->accessor($arguments[1], "the part [{$part['name']}]"), 'part' => 'list', 'bool' => false];
        }

        if ($item->unpack && $value instanceof Expr\Ternary) {
            return $this->scalarPart($value);
        }

        $this->unreadable('A multipart part is in none of the three forms the generator writes.');
    }

    /**
     * `$this->x === null ? [] : [new MultipartValue(name: 'wire', value: $this->x)]`: nothing when the property is
     * null and one part otherwise, which sends that property, a boolean as `$this->x ? '1' : '0'`.
     *
     * @return PhpMember
     */
    private function scalarPart(Expr\Ternary $choice): array
    {
        $sent = $choice->else instanceof Expr\Array_ && count($choice->else->items) === 1 ? ($choice->else->items[0] ?? null) : null;
        if ($sent === null || $sent->key !== null || $sent->unpack || $sent->byRef || ! $sent->value instanceof Expr\New_) {
            $this->unreadable('A multipart part is in none of the three forms the generator writes.');
        }
        $part = $this->multipartValue($sent->value);
        $name = $part['name'];

        $guard = $choice->cond;
        if (! $guard instanceof Expr\BinaryOp\Identical || ! self::isNull($guard->right) || ! $choice->if instanceof Expr\Array_ || $choice->if->items !== []) {
            $this->unreadable("The part [{$name}] is not left out exactly when its property is null.");
        }
        $accessor = $this->accessor($guard->left, "the part [{$name}]");
        if (isset($part['filename'])) {
            $this->unreadable("The part [{$name}] carries a file name and is not the file.");
        }

        // A boolean is sent as '1' or '0': `$this->x ? '1' : '0'`.
        $sends = $part['value'];
        $bool = $sends instanceof Expr\Ternary;
        if ($bool && (! $sends->if instanceof Scalar\String_ || $sends->if->value !== '1' || ! $sends->else instanceof Scalar\String_ || $sends->else->value !== '0')) {
            $this->unreadable("The part [{$name}] does not send a boolean as '1' or '0'.");
        }
        if ($this->accessor($bool ? $sends->cond : $sends, "the part [{$name}]") !== $accessor) {
            $this->unreadable("The part [{$name}] tests one property and sends another.");
        }

        return ['wire' => $name, 'accessor' => $accessor, 'part' => 'scalar', 'bool' => $bool];
    }

    /**
     * `new MultipartValue(name: 'wire', value: …)`, with `filename: …` on the file: Saloon's class, built from named
     * arguments and no others.
     *
     * @return array{name: string, value: Node\Expr, filename?: Node\Expr}
     */
    private function multipartValue(Expr\New_ $new): array
    {
        if (! $new->class instanceof Node\Name || $new->class->toString() !== self::MULTIPART_VALUE) {
            $this->unreadable('A part is built with something other than a Saloon MultipartValue.');
        }
        $named = [];
        foreach ($new->args as $argument) {
            $name = $argument instanceof Node\Arg && ! $argument->unpack && ! $argument->byRef ? $argument->name?->toString() : null;
            if (! $argument instanceof Node\Arg || $name === null || isset($named[$name]) || ! in_array($name, ['name', 'value', 'filename'], true)) {
                $this->unreadable('A MultipartValue is not built from a literal name and a value.');
            }
            $named[$name] = $argument->value;
        }
        if (! ($named['name'] ?? null) instanceof Scalar\String_ || ! isset($named['value'])) {
            $this->unreadable('A MultipartValue is not built from a literal name and a value.');
        }
        $part = ['name' => $named['name']->value, 'value' => $named['value']];
        if (isset($named['filename'])) {
            $part['filename'] = $named['filename'];
        }

        return $part;
    }

    /**
     * `defaultQuery()`, whole and in this order: `$query = ['wire' => $this->accessor, …];`, one loop for each
     * bracketed family ({@see self::family()}), and `return array_filter($query, fn ($value) => $value !== null);`.
     * A request with no query has no such method.
     *
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    private function query(?Stmt\ClassMethod $method): array
    {
        if ($method === null) {
            return [[], []];
        }
        $statements = $method->stmts ?? [];
        $first = array_shift($statements);
        $last = array_pop($statements);

        $listed = $first instanceof Stmt\Expression && $first->expr instanceof Expr\Assign ? $first->expr : null;
        if ($listed === null || ! self::isVariable($listed->var, 'query') || ! $listed->expr instanceof Expr\Array_) {
            $this->unreadable('defaultQuery() does not begin by listing its parameters in $query.');
        }
        $query = [];
        foreach ($listed->expr->items as $item) {
            if ($item->unpack || $item->byRef || ! $item->key instanceof Scalar\String_) {
                $this->unreadable('A query parameter is not a string key with a property.');
            }
            if (isset($query[$item->key->value])) {
                $this->unreadable("The query parameter [{$item->key->value}] is listed twice.");
            }
            $query[$item->key->value] = $this->accessor($item->value, "the query parameter [{$item->key->value}]");
        }

        $families = [];
        foreach ($statements as $statement) {
            if (! $statement instanceof Stmt\Foreach_) {
                $this->unreadable('defaultQuery() holds a statement the generator does not write.');
            }
            [$prefix, $accessor] = $this->family($statement);
            if (isset($families[$prefix])) {
                $this->unreadable("The query family [{$prefix}] is written twice.");
            }
            $families[$prefix] = $accessor;
        }

        if (! $last instanceof Stmt\Return_ || ! self::withoutNulls($last->expr)) {
            $this->unreadable('defaultQuery() does not return $query without its null values.');
        }

        return [$query, $families];
    }

    /**
     * One family: `foreach ($this->accessor as $facet => $value) { $query["prefix[{$facet}]"] = $value; }`.
     *
     * @return array{0: string, 1: string} the prefix, and the property looped over
     */
    private function family(Stmt\Foreach_ $loop): array
    {
        $facet = self::variable($loop->keyVar);
        $value = self::variable($loop->valueVar);
        $write = count($loop->stmts) === 1 && $loop->stmts[0] instanceof Stmt\Expression ? $loop->stmts[0]->expr : null;
        if (! $write instanceof Expr\Assign || ! $write->var instanceof Expr\ArrayDimFetch) {
            $this->unreadable('A query family is not written as prefix[facet].');
        }
        $key = $write->var->dim;
        $parts = $key instanceof Scalar\InterpolatedString ? $key->parts : [];
        $prefix = ($parts[0] ?? null) instanceof Node\InterpolatedStringPart ? $parts[0]->value : '';
        $closing = $parts[2] ?? null;
        if ($facet === null || count($parts) !== 3 || strlen($prefix) < 2 || ! str_ends_with($prefix, '[') || ! self::isVariable($parts[1] ?? null, $facet)
            || ! $closing instanceof Node\InterpolatedStringPart || $closing->value !== ']') {
            $this->unreadable('A query family is not written as prefix[facet].');
        }
        if (! self::isVariable($write->var->var, 'query')) {
            $this->unreadable("The query family [{$prefix}facet]] is not written into \$query.");
        }
        if ($value === null || $value === $facet || $loop->byRef || ! self::isVariable($write->expr, $value)) {
            $this->unreadable("The query family [{$prefix}facet]] does not send the value of each facet as it is.");
        }

        return [substr($prefix, 0, -1), $this->accessor($loop->expr, 'a query family')];
    }

    /** `array_filter($query, fn ($value) => $value !== null)`: the query without the parameters left unset. */
    private static function withoutNulls(?Expr $returned): bool
    {
        if (! $returned instanceof Expr\FuncCall || ! $returned->name instanceof Node\Name || $returned->name->toString() !== 'array_filter') {
            return false;
        }
        $arguments = self::positional($returned->args) ?? [];
        $kept = $arguments[1] ?? null;
        if (count($arguments) !== 2 || ! self::isVariable($arguments[0], 'query') || ! $kept instanceof Expr\ArrowFunction) {
            return false;
        }
        $value = self::callbackParameter($kept);

        return $value !== null && $kept->expr instanceof Expr\BinaryOp\NotIdentical && self::isVariable($kept->expr->left, $value) && self::isNull($kept->expr->right);
    }

    /**
     * The sending methods of a resource class. A method that returns `$this->connector->send(new X(…))` is a raw
     * method: it passes one argument for each parameter of the constructor, by position, and each is a parameter
     * of its own, a member of the payload array a `body` hint asks for, or a constant. The first other method that
     * calls a raw method is its typed method, and a method that returns what a typed method returns is an alias of
     * it, a PHP convenience with no counterpart in a surface. Both forward in one form only: the method's own
     * parameters, each once and in order ({@see self::forwards()}); an alias is also held to the parameters of the
     * method it names.
     *
     * @param  array<string, PhpRequest>  $requests
     * @param  array<string, string>  $aliases
     * @return list<PhpMethod>
     */
    private function resource(Stmt\Class_ $class, array $requests, array $aliases): array
    {
        $methods = [];
        $raw = [];
        $typed = [];
        foreach ($class->getMethods() as $method) {
            $name = $method->name->toString();
            $params = array_map(fn (Node\Param $param): array => $this->param($param), array_values($method->params));
            $sent = $this->sent($method);
            if ($sent !== null) {
                if (! $sent->class instanceof Node\Name) {
                    $this->unreadable("The method [{$name}] sends a request whose class is not named.");
                }
                $identity = self::identity($sent->class->toString());
                $identity = $aliases[$identity] ?? $identity;
                if (! isset($requests[$identity])) {
                    $this->unreadable("The method [{$name}] sends [{$identity}], which is not a request class of the client.");
                }
                $raw[$name] = count($methods);
                $methods[] = [
                    'raw' => $name, 'typed' => null, 'request' => $identity, 'params' => $params, 'typedParams' => null,
                    'arguments' => $this->arguments($name, $sent, $params, count($requests[$identity]['params'])),
                    'returns' => 'none', 'projection' => null, 'refusals' => [],
                ];

                continue;
            }

            $calls = [];
            $names = [];
            foreach ($this->finder->findInstanceOf($method->stmts ?? [], Expr\MethodCall::class) as $call) {
                if ($call->var instanceof Expr\Variable && $call->var->name === 'this' && $call->name instanceof Node\Identifier) {
                    $calls[] = $call;
                    $names[] = $call->name->toString();
                }
            }
            if (array_filter($names, fn (string $callee): bool => isset($raw[$callee]) || isset($typed[$callee])) === []) {
                $this->unreadable("The method [{$name}] neither sends a request nor calls a method that does.");
            }
            if (count($calls) !== 1) {
                $this->unreadable("The method [{$name}] calls more than one method of the resource.");
            }
            $of = $names[0];
            if (isset($raw[$of]) && $methods[$raw[$of]]['typed'] === null) {
                $this->forwards($name, $of, $calls[0], $params, $methods[$raw[$of]]['params']);
                $methods[$raw[$of]] = [...$methods[$raw[$of]], 'typed' => $name, 'typedParams' => $params, ...$this->typed($method)];
                $typed[$name] = $params;

                continue;
            }
            if (! isset($typed[$of])) {
                $this->unreadable("The method [{$name}] calls [{$of}], which already has its typed method.");
            }
            $statement = $method->stmts[0] ?? null;
            if (count($method->stmts ?? []) !== 1 || ! $statement instanceof Stmt\Return_ || $statement->expr !== $calls[0]) {
                $this->unreadable("The method [{$name}] does not return what [{$of}] returns and nothing else.");
            }
            $this->forwards($name, $of, $calls[0], $params, $typed[$of]);
            if ($params !== $typed[$of]) {
                $this->unreadable("The method [{$name}] does not take the parameters of [{$of}], of which it is another name.");
            }
        }

        return $methods;
    }

    private function sent(Stmt\ClassMethod $method): ?Expr\New_
    {
        $statement = $method->stmts[0] ?? null;
        if (count($method->stmts ?? []) !== 1 || ! $statement instanceof Stmt\Return_) {
            return null;
        }
        $call = $statement->expr;
        if (! $call instanceof Expr\MethodCall || ! $call->name instanceof Node\Identifier || $call->name->toString() !== 'send'
            || ! $call->var instanceof Expr\PropertyFetch || ! $call->var->name instanceof Node\Identifier || $call->var->name->toString() !== 'connector'
            || ! self::isVariable($call->var->var, 'this')) {
            return null;
        }
        $arguments = self::positional($call->args) ?? [];

        return count($arguments) === 1 && $arguments[0] instanceof Expr\New_ ? $arguments[0] : null;
    }

    /**
     * What a raw method passes to the constructor: one argument for each of its parameters, by position. Every
     * variable is a parameter of the method, and every parameter of the method is passed on.
     *
     * @param  list<PhpParam>  $params  the method's own
     * @return list<PhpArgument>
     */
    private function arguments(string $name, Expr\New_ $sent, array $params, int $taken): array
    {
        $values = self::positional($sent->args);
        if ($values === null || count($values) !== $taken) {
            $this->unreadable("The method [{$name}] does not pass the constructor one argument for each of its {$taken} parameters, by position.");
        }
        $arguments = array_map(fn (Expr $value): array => $this->argument($value), $values);

        $own = array_column($params, 'name');
        $passed = array_filter(array_column($arguments, 'name'), is_string(...));
        foreach (array_diff($passed, $own) as $variable) {
            $this->unreadable("The method [{$name}] passes [\${$variable}], which is not a parameter of it.");
        }
        foreach (array_diff($own, $passed) as $parameter) {
            $this->unreadable("The method [{$name}] takes [\${$parameter}] and does not pass it on.");
        }

        return $arguments;
    }

    /**
     * The one form a typed method or an alias forwards in: `$this->callee($a, $b, …)` with its own parameters, each
     * once and in order, one for each parameter of the method it calls. A constant, a reordering or a parameter
     * left out is a method that does something else with what its caller gave it.
     *
     * @param  list<PhpParam>  $params  the forwarding method's own
     * @param  list<PhpParam>  $taken  the parameters of the method it calls
     */
    private function forwards(string $name, string $callee, Expr\MethodCall $call, array $params, array $taken): void
    {
        $values = self::positional($call->args);
        $passed = $values === null ? null : array_map(fn (Expr $value): ?string => self::variable($value), $values);
        if ($passed !== array_column($params, 'name')) {
            $this->unreadable("The method [{$name}] does not pass its own parameters on to [{$callee}], each once and in order.");
        }
        if (count($params) !== count($taken)) {
            $this->unreadable("The method [{$name}] passes [{$callee}] ".count($params).' of its '.count($taken).' parameters.');
        }
    }

    /**
     * What a raw method passes for one constructor parameter: its own parameter, a member of the payload array a
     * `body` hint asks for (`$payload['wire']`, or `$payload['wire'] ?? <constant>` when the member may be left
     * out), or a constant the method fixes.
     *
     * @return PhpArgument
     */
    private function argument(Expr $value): array
    {
        if ($value instanceof Expr\Variable && is_string($value->name)) {
            return ['kind' => 'variable', 'name' => $value->name, 'wire' => null, 'value' => null, 'optional' => false];
        }
        $optional = $value instanceof Expr\BinaryOp\Coalesce;
        $member = $optional ? $value->left : $value;
        if ($member instanceof Expr\ArrayDimFetch && $member->var instanceof Expr\Variable && is_string($member->var->name) && $member->dim instanceof Scalar\String_) {
            return ['kind' => 'payload', 'name' => $member->var->name, 'wire' => $member->dim->value, 'value' => $optional ? $this->constant($value->right) : null, 'optional' => $optional];
        }

        return ['kind' => 'constant', 'name' => null, 'wire' => null, 'value' => $this->constant($value), 'optional' => false];
    }

    /**
     * What a typed method makes of the response: one adapter object (`X::fromResponse(…)`), a list of them
     * (`X::fromArray($row)` for each row) or a projection of the JSON body (`->json('path')` with required members).
     * It also reads the refusals the method dispatches before the success path.
     *
     * @return array{returns: string, projection: ?PhpProjection, refusals: array<int|string, list<string>>}
     */
    private function typed(Stmt\ClassMethod $method): array
    {
        $name = $method->name->toString();
        $statements = $method->stmts ?? [];
        $last = $statements === [] ? null : $statements[count($statements) - 1];
        if (! $last instanceof Stmt\Return_ || $last->expr === null) {
            $this->unreadable("The typed method [{$name}] does not end by returning a value.");
        }

        $refusals = [];
        foreach ($this->finder->findInstanceOf($statements, Stmt\If_::class) as $if) {
            $cond = $if->cond;
            if (! $cond instanceof Expr\BinaryOp\Identical || ! $cond->left instanceof Expr\MethodCall || ! $cond->left->name instanceof Node\Identifier
                || $cond->left->name->toString() !== 'status' || ! $cond->right instanceof Scalar\Int_) {
                continue;
            }
            $required = [];
            foreach ($this->finder->findInstanceOf($if->stmts, Expr\FuncCall::class) as $call) {
                $key = $call->getArgs()[0]->value ?? null;
                if ($call->name instanceof Node\Name && $call->name->toString() === 'array_key_exists' && $key instanceof Scalar\String_) {
                    $required[] = $key->value;
                }
            }
            $refusals[$cond->right->value] = $required;
        }

        $made = [];
        foreach ($this->finder->findInstanceOf([$last], Expr\StaticCall::class) as $call) {
            if ($call->name instanceof Node\Identifier) {
                $made[] = $call->name->toString();
            }
        }
        if (in_array('fromResponse', $made, true)) {
            return ['returns' => 'one', 'projection' => null, 'refusals' => $refusals];
        }
        if (in_array('fromArray', $made, true)) {
            return ['returns' => 'list', 'projection' => null, 'refusals' => $refusals];
        }

        $json = null;
        foreach ($this->finder->findInstanceOf($statements, Expr\MethodCall::class) as $call) {
            if ($call->name instanceof Node\Identifier && $call->name->toString() === 'json') {
                $json = $call;
            }
        }
        $type = $method->returnType instanceof Node\Identifier ? $method->returnType->toString() : '';
        if ($json === null || ($type !== 'array' && $type !== 'string')) {
            $this->unreadable("The typed method [{$name}] returns neither an adapter nor a projection of the JSON body.");
        }
        $path = $json->getArgs()[0]->value ?? null;
        if ($path !== null && ! $path instanceof Scalar\String_) {
            $this->unreadable("The typed method [{$name}] projects a path that is not a literal.");
        }
        $required = [];
        foreach ($this->finder->findInstanceOf($statements, Expr\FuncCall::class) as $call) {
            $tested = $call->getArgs()[0]->value ?? null;
            $tested = $tested instanceof Expr\BinaryOp\Coalesce ? $tested->left : null;
            if ($call->name instanceof Node\Name && $call->name->toString() === 'is_string'
                && $tested instanceof Expr\ArrayDimFetch && $tested->dim instanceof Scalar\String_) {
                $required[] = $tested->dim->value;
            }
        }

        return ['returns' => 'projection', 'projection' => ['type' => $type, 'path' => $path?->value, 'required' => $required], 'refusals' => $refusals];
    }

    /** The single expression a method returns. */
    private function returned(Stmt\Class_ $class, string $method): Expr
    {
        $statements = $class->getMethod($method)->stmts ?? [];
        $statement = $statements[0] ?? null;
        if (count($statements) !== 1 || ! $statement instanceof Stmt\Return_ || $statement->expr === null) {
            $this->unreadable("{$method}() is not a single return.");
        }

        return $statement->expr;
    }

    /** The property name of `$this->name`. */
    private function accessor(Node $node, string $what): string
    {
        if (! $node instanceof Expr\PropertyFetch || ! $node->var instanceof Expr\Variable || $node->var->name !== 'this' || ! $node->name instanceof Node\Identifier) {
            $this->unreadable(ucfirst($what).' is not a property of the request.');
        }

        return $node->name->toString();
    }

    private function constant(Expr $value): mixed
    {
        try {
            return $this->evaluator->evaluateDirectly($value);
        } catch (ConstExprEvaluationException $exception) {
            $this->unreadable('A default or a fixed argument is not a constant: '.$exception->getMessage());
        }
    }

    /** The name of a plain variable. */
    private static function variable(?Node $node): ?string
    {
        return $node instanceof Expr\Variable && is_string($node->name) ? $node->name : null;
    }

    private static function isVariable(?Node $node, string $name): bool
    {
        return self::variable($node) === $name;
    }

    private static function isNull(?Node $node): bool
    {
        return $node instanceof Expr\ConstFetch && $node->name->toLowerString() === 'null';
    }

    /**
     * The arguments of a call that passes every one plainly, by position: none named, none spread.
     *
     * @param  array<Node>  $arguments
     * @return ?list<Expr>
     */
    private static function positional(array $arguments): ?array
    {
        $values = [];
        foreach ($arguments as $argument) {
            if (! $argument instanceof Node\Arg || $argument->name !== null || $argument->unpack || $argument->byRef) {
                return null;
            }
            $values[] = $argument->value;
        }

        return $values;
    }

    /** The one parameter of `fn ($value) => …`: untyped, by value, with no default. */
    private static function callbackParameter(Expr\ArrowFunction $function): ?string
    {
        $param = $function->params[0] ?? null;
        if (count($function->params) !== 1 || $function->byRef || $param === null || $param->byRef || $param->variadic || $param->default !== null || $param->type !== null) {
            return null;
        }

        return self::variable($param->var);
    }

    /** `Vendor\Client\Requests\Domain\Class` as `Domain/Class`. */
    private static function identity(string $class): string
    {
        return implode('/', array_slice(explode('\\', $class), -2));
    }

    private function unreadable(string $detail): never
    {
        throw new UnreadablePhpClient($this->file, $detail);
    }
}
