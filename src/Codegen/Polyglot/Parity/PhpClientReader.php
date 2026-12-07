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
     * A part of a multipart body, in one of the three forms the generator writes: the file
     * (`new MultipartValue(name:, value:, filename:)`), a list (`...array_map(fn ($value) => new MultipartValue(…), $this->x)`)
     * or a scalar left out when null (`...($this->x === null ? [] : [new MultipartValue(…)])`).
     *
     * @return PhpMember
     */
    private function part(Node\ArrayItem $item): array
    {
        $value = $item->value;
        if (! $item->unpack && $value instanceof Expr\New_) {
            $part = $this->multipartValue($value);
            if (! isset($part['filename']) || $this->accessor($part['filename'], 'a file name') !== 'fileName') {
                $this->unreadable("The part [{$part['name']}] is always sent and is not the file.");
            }

            return ['wire' => $part['name'], 'accessor' => $this->accessor($part['value'], "the part [{$part['name']}]"), 'part' => 'file', 'bool' => false];
        }

        if ($item->unpack && $value instanceof Expr\FuncCall && $value->name instanceof Node\Name && $value->name->toString() === 'array_map') {
            $arguments = $value->getArgs();
            $each = $arguments[0]->value ?? null;
            if (count($arguments) !== 2 || ! $each instanceof Expr\ArrowFunction || ! $each->expr instanceof Expr\New_) {
                $this->unreadable('A list part is not one MultipartValue for each element.');
            }
            $part = $this->multipartValue($each->expr);

            return ['wire' => $part['name'], 'accessor' => $this->accessor($arguments[1]->value, "the part [{$part['name']}]"), 'part' => 'list', 'bool' => false];
        }

        if ($item->unpack && $value instanceof Expr\Ternary && $value->cond instanceof Expr\BinaryOp\Identical
            && $value->else instanceof Expr\Array_ && count($value->else->items) === 1 && $value->else->items[0]->value instanceof Expr\New_) {
            $part = $this->multipartValue($value->else->items[0]->value);
            $accessor = $this->accessor($value->cond->left, "the part [{$part['name']}]");
            // A boolean is sent as '1' or '0': `$this->x ? '1' : '0'`.
            $bool = $part['value'] instanceof Expr\Ternary;
            if ($this->accessor($bool ? $part['value']->cond : $part['value'], "the part [{$part['name']}]") !== $accessor) {
                $this->unreadable("The part [{$part['name']}] tests one property and sends another.");
            }

            return ['wire' => $part['name'], 'accessor' => $accessor, 'part' => 'scalar', 'bool' => $bool];
        }

        $this->unreadable('A multipart part is in none of the three forms the generator writes.');
    }

    /**
     * @return array{name: string, value: Node\Expr, filename?: Node\Expr}
     */
    private function multipartValue(Expr\New_ $new): array
    {
        $named = [];
        foreach ($new->getArgs() as $argument) {
            if ($argument->name !== null) {
                $named[$argument->name->toString()] = $argument->value;
            }
        }
        if (! ($named['name'] ?? null) instanceof Scalar\String_ || ! isset($named['value']) || array_diff(array_keys($named), ['name', 'value', 'filename']) !== []) {
            $this->unreadable('A MultipartValue is not built from a literal name and a value.');
        }
        $part = ['name' => $named['name']->value, 'value' => $named['value']];
        if (isset($named['filename'])) {
            $part['filename'] = $named['filename'];
        }

        return $part;
    }

    /**
     * `defaultQuery()`: plain parameters as `$query = ['wire' => $this->accessor, …]`, then one loop per bracketed
     * family writing `$query["prefix[{$facet}]"]`.
     *
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    private function query(?Stmt\ClassMethod $method): array
    {
        $query = [];
        $families = [];
        foreach ($method->stmts ?? [] as $statement) {
            if ($statement instanceof Stmt\Expression && $statement->expr instanceof Expr\Assign && $statement->expr->expr instanceof Expr\Array_) {
                foreach ($statement->expr->expr->items as $item) {
                    if ($item->unpack || ! $item->key instanceof Scalar\String_) {
                        $this->unreadable('A query parameter is not a string key with a property.');
                    }
                    $query[$item->key->value] = $this->accessor($item->value, "the query parameter [{$item->key->value}]");
                }
            } elseif ($statement instanceof Stmt\Foreach_) {
                $write = $statement->stmts[0] ?? null;
                $key = $write instanceof Stmt\Expression && $write->expr instanceof Expr\Assign && $write->expr->var instanceof Expr\ArrayDimFetch
                    ? $write->expr->var->dim
                    : null;
                $prefix = $key instanceof Scalar\InterpolatedString && ($key->parts[0] ?? null) instanceof Node\InterpolatedStringPart
                    ? $key->parts[0]->value
                    : '';
                if (count($statement->stmts) !== 1 || ! str_ends_with($prefix, '[')) {
                    $this->unreadable('A query family is not written as prefix[facet].');
                }
                $families[substr($prefix, 0, -1)] = $this->accessor($statement->expr, 'a query family');
            } elseif (! $statement instanceof Stmt\Return_) {
                $this->unreadable('defaultQuery() holds a statement the generator does not write.');
            }
        }

        return [$query, $families];
    }

    /**
     * The sending methods of a resource class. A method that returns `$this->connector->send(new X(…))` is a raw
     * method; the first other method that calls it is its typed method; a method that calls a typed method is an
     * alias of it, which is a PHP convenience and is not read.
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
                    'raw' => $name, 'typed' => null, 'request' => $identity,
                    'arguments' => array_values(array_map(fn (Node\Arg $argument): array => $this->argument($argument->value), $sent->getArgs())),
                    'returns' => 'none', 'projection' => null, 'refusals' => [],
                ];

                continue;
            }

            $called = [];
            foreach ($this->finder->findInstanceOf($method->stmts ?? [], Expr\MethodCall::class) as $call) {
                if ($call->var instanceof Expr\Variable && $call->var->name === 'this' && $call->name instanceof Node\Identifier) {
                    $called[] = $call->name->toString();
                }
            }
            $of = array_values(array_filter($called, fn (string $callee): bool => isset($raw[$callee])))[0] ?? null;
            if ($of !== null && $methods[$raw[$of]]['typed'] === null) {
                $methods[$raw[$of]] = [...$methods[$raw[$of]], 'typed' => $name, ...$this->typed($method)];
                $typed[$name] = true;

                continue;
            }
            if (array_filter($called, fn (string $callee): bool => isset($typed[$callee])) === []) {
                $this->unreadable("The method [{$name}] neither sends a request nor calls a method that does.");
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
            || ! $call->var instanceof Expr\PropertyFetch || ! $call->var->name instanceof Node\Identifier || $call->var->name->toString() !== 'connector') {
            return null;
        }
        $request = $call->getArgs()[0]->value ?? null;

        return $request instanceof Expr\New_ ? $request : null;
    }

    /**
     * What a raw method passes for one constructor parameter: its own parameter, a member of the payload array a
     * `body` hint asks for, or a constant the method fixes.
     *
     * @return PhpArgument
     */
    private function argument(Expr $value): array
    {
        if ($value instanceof Expr\Variable && is_string($value->name)) {
            return ['kind' => 'variable', 'name' => $value->name, 'wire' => null, 'value' => null];
        }
        $member = $value instanceof Expr\BinaryOp\Coalesce ? $value->left : $value;
        if ($member instanceof Expr\ArrayDimFetch && $member->var instanceof Expr\Variable && is_string($member->var->name) && $member->dim instanceof Scalar\String_) {
            return ['kind' => 'payload', 'name' => $member->var->name, 'wire' => $member->dim->value, 'value' => null];
        }

        return ['kind' => 'constant', 'name' => null, 'wire' => null, 'value' => $this->constant($value)];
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
