<?php

namespace Splicewire\Beam\Codegen\Polyglot;

use Illuminate\Support\Str;
use Splicewire\Beam\Codegen\Polyglot\Surface\Arg;
use Splicewire\Beam\Codegen\Polyglot\Surface\ArgLocation;
use Splicewire\Beam\Codegen\Polyglot\Surface\Body;
use Splicewire\Beam\Codegen\Polyglot\Surface\BodyKind;
use Splicewire\Beam\Codegen\Polyglot\Surface\BodyMember;
use Splicewire\Beam\Codegen\Polyglot\Surface\DroppedParameter;
use Splicewire\Beam\Codegen\Polyglot\Surface\DroppedReason;
use Splicewire\Beam\Codegen\Polyglot\Surface\EnumType;
use Splicewire\Beam\Codegen\Polyglot\Surface\Method;
use Splicewire\Beam\Codegen\Polyglot\Surface\RecordField;
use Splicewire\Beam\Codegen\Polyglot\Surface\RecordType;
use Splicewire\Beam\Codegen\Polyglot\Surface\Refusal;
use Splicewire\Beam\Codegen\Polyglot\Surface\Request;
use Splicewire\Beam\Codegen\Polyglot\Surface\Returns;
use Splicewire\Beam\Codegen\Polyglot\Surface\ReturnsKind;
use Splicewire\Beam\Codegen\Polyglot\Surface\Service;
use Splicewire\Beam\Codegen\Polyglot\Surface\Surface;
use Splicewire\Beam\Codegen\Polyglot\Surface\SurfaceType;
use Splicewire\Beam\Codegen\Polyglot\Surface\TypeKind;
use Splicewire\Beam\Codegen\SdkNaming;

/**
 * Turns the SDK model and the client options into the one description the Go emitter, the Rust emitter and the wire
 * corpus read (`docs/go-and-rust-client-contract.md`, section 2).
 *
 * The PHP client is the oracle, so every rule here is {@see \Splicewire\Beam\Codegen\SplicewireClientGenerator}'s
 * rule, written a second time. The two share one thing, {@see SdkNaming::classNameFor()}, because the contract defines
 * `Request.name` as its result. Everything else is held equal by {@see Parity\SurfaceParity}, which reads the PHP
 * client the generator wrote and compares it with this description.
 *
 * Where the generator has no defined answer, or the contract covers no such shape, the resolver stops with an
 * {@see UncoveredShape}. The one thing it leaves out without stopping is a query parameter the PHP client cannot
 * send; each is listed on its request ({@see Request::$dropped}).
 */
final class SurfaceResolver
{
    public const CONTRACT = 1;

    /**
     * The names the PHP generator keeps for Saloon's base request. A body member or a multipart part with one of them
     * takes a `Field` suffix in PHP, and the surface names it the same way. PHP renames nothing else.
     */
    private const SALOON_RESERVED = ['config', 'headers', 'query', 'method', 'connector', 'middleware', 'response', 'body'];

    /**
     * The properties Saloon's request declares (saloonphp/saloon 4.5.2). PHP writes every argument as a property of
     * the request class, so an argument left with one of these names is refused: the PHP class does not load, or
     * (`response` as an optional string) loads and takes the argument for the class of its response. The first five
     * the generator keeps, and so renames on a body member; the other ten it renames nowhere. `body`, which it keeps
     * too, is declared by the body traits alone: it is refused on a request that has a body and described on one
     * that has none. `connector` and `middleware` are not properties of the request, so PHP writes a working class
     * and the surface describes it (contract section 3, "Names PHP keeps").
     */
    private const SALOON_DECLARED = [
        'config', 'headers', 'query', 'method', 'response',
        'authenticator', 'mockClient', 'allowBaseUrlOverride', 'throwOnMaxTries', 'useExponentialBackoff', 'retryInterval', 'tries', 'middlewarePipeline', 'delay', 'macros',
    ];

    /** Members every error body may hold. A refusal that requires only these cannot be told from any other error. */
    private const GENERIC_ERROR_KEYS = ['success', 'message', 'errors', 'data', 'statusCode', 'meta'];

    /** The `meta` keys the polyglot model source writes on every operation. */
    private const MODEL_META = ['parameterLocations', 'requestContent', 'responseContent', 'streamEvents'];

    private const MEDIA_JSON = 'application/json';

    private const MEDIA_MULTIPART = 'multipart/form-data';

    private const MEDIA_STREAM = 'text/event-stream';

    private const PLACEHOLDER = '/\{(\w+)\}/';

    private const IDENTIFIER = '/^[A-Za-z_][A-Za-z0-9_]*$/D';

    private const FAMILY = '/^([A-Za-z_][A-Za-z0-9_]*)\[(.*)\]$/D';

    private const HASHED = '/^(.+)__([0-9a-f]{64})$/D';

    private const PRIMITIVES = [
        'string' => TypeKind::String,
        'uuid' => TypeKind::Uuid,
        'int' => TypeKind::Int,
        'float' => TypeKind::Float,
        'bool' => TypeKind::Bool,
        'timestamp' => TypeKind::Timestamp,
        'bytes' => TypeKind::Bytes,
        'json' => TypeKind::Json,
    ];

    /** @var array<string, array<string, mixed>> `"VERB /path"` to operation */
    private array $operations = [];

    /** @var array<string, array<string, mixed>> */
    private array $records = [];

    /** @var array<string, array<string, mixed>> */
    private array $enums = [];

    /** @var array<string, array<string, mixed>> */
    private array $aliases = [];

    /** @var array<string, string> component to emitted type name, for every component of the model */
    private array $typeNames = [];

    /** @var array<string, string> reached record or enum to the operation that reached it first */
    private array $reached = [];

    /** @var array<string, true> emitted type names that are refusals, in the order first declared */
    private array $refusalTypes = [];

    /** The operation being resolved, for the message of a refusal. */
    private ?string $at = null;

    /**
     * @param  array<string, mixed>  $model
     * @param  array<string, mixed>  $options
     */
    private function __construct(
        private readonly array $model,
        private readonly array $options,
    ) {}

    /**
     * @param  array<string, mixed>  $model  the model as a generator receives it (`CodegenModel::toArray()`), from the polyglot model source
     * @param  array<string, mixed>  $options  `domains`, `requests`, the keys of `data`, and the stacks' own `methods`
     *
     * @throws UncoveredShape
     */
    public static function resolve(array $model, array $options): Surface
    {
        return (new self($model, $options))->surface();
    }

    private function surface(): Surface
    {
        $registry = $this->registry();
        $this->index();

        $registered = array_merge(...array_values($registry));
        $missing = array_values(array_filter($registered, fn (string $key): bool => ! isset($this->operations[$key])));
        if ($missing !== []) {
            $this->refuse(UncoveredReason::RegisteredOperationMissing, 'The registry lists operations the model does not have: '.implode(', ', $missing).'.');
        }
        $overrides = $this->overrides($registered);

        $services = [];
        foreach ($registry as $domain => $keys) {
            $methods = [];
            $requestNames = [];
            $methodNames = [];
            foreach ($keys as $key) {
                $this->at = $key;
                $op = $this->operations[$key];
                $hint = (array) (((array) ($this->options['requests'] ?? []))[$key] ?? []);
                [$request, $plan, $bodyWires] = $this->request($key, $op, $hint);

                $folded = self::fold($request->name);
                if (isset($requestNames[$folded])) {
                    $this->refuse(UncoveredReason::RequestNameTwice, "Its request class is [{$request->name}], which [{$requestNames[$folded]}] already is in [{$domain}].");
                }
                $requestNames[$folded] = $key;

                foreach ($this->methods($domain, $op, $hint, $request, $plan, $bodyWires, $overrides[$key] ?? []) as $method) {
                    $folded = self::fold($method->name);
                    if (isset($methodNames[$folded])) {
                        $this->refuse(UncoveredReason::MethodNameTwice, "Its method [{$method->name}] and the method [{$methodNames[$folded]}] of [{$domain}] are one name in Go or Rust; set a methods override.");
                    }
                    $methodNames[$folded] = $method->name;
                    $methods[] = $method;
                }
            }
            $services[] = new Service($domain, $methods);
        }

        [$types, $enums] = $this->types();
        $this->checkInputNames($services, $types, $enums);

        return new Surface(self::CONTRACT, $services, $types, $enums, array_keys($this->refusalTypes));
    }

    /**
     * The registry: domain to its `"VERB /path"` keys, each key in one domain, once.
     *
     * @return array<string, list<string>>
     */
    private function registry(): array
    {
        if (array_key_exists('include', $this->options)) {
            $this->refuse(UncoveredReason::IncludeOption, 'The options carry include; operations are registered under domains.');
        }
        $domains = $this->options['domains'] ?? null;
        if (! is_array($domains)) {
            $this->refuse(UncoveredReason::DomainsNotRegistry, 'The domains option is missing or is not a map.');
        }

        $registry = [];
        $owner = [];
        foreach ($domains as $domain => $keys) {
            if (! is_string($domain) || $domain === '' || ! is_array($keys)) {
                $this->refuse(UncoveredReason::DomainsNotRegistry, 'Each entry of domains is a domain name with a list of "VERB /path" keys.');
            }
            $registry[$domain] = [];
            foreach ($keys as $key) {
                if (! is_string($key)) {
                    $this->refuse(UncoveredReason::DomainsNotRegistry, "The domain [{$domain}] lists something that is not a \"VERB /path\" key.");
                }
                if (isset($owner[$key])) {
                    $this->at = $key;
                    $this->refuse(UncoveredReason::RegisteredTwice, "It is registered in [{$owner[$key]}] and again in [{$domain}].");
                }
                $owner[$key] = $domain;
                $registry[$domain][] = $key;
            }
        }

        return $registry;
    }

    /**
     * Index the model, and name every component. A hash-suffixed component (`Name__<64 hex>`) is named for its short
     * name, and keeps the first eight hex digits when any other component of the model has that short name.
     */
    private function index(): void
    {
        // Two operations with one key cannot come from an OpenAPI document; the later one stands, as in PHP.
        foreach ((array) ($this->model['operations'] ?? []) as $op) {
            $this->operations["{$op['method']} {$op['path']}"] = $op;
        }
        foreach (['records', 'enums', 'aliases'] as $kind) {
            foreach ((array) ($this->model[$kind] ?? []) as $component) {
                $this->{$kind}[(string) $component['name']] = $component;
            }
        }

        $parts = [];
        $shared = [];
        foreach ([$this->records, $this->enums, $this->aliases] as $components) {
            foreach (array_keys($components) as $component) {
                $component = (string) $component;
                $parts[$component] = preg_match(self::HASHED, $component, $m) === 1 ? [$m[1], $m[2]] : [$component, null];
                $shared[$parts[$component][0]] = ($shared[$parts[$component][0]] ?? 0) + 1;
            }
        }
        foreach ($parts as $component => [$short, $hash]) {
            $this->typeNames[$component] = $hash !== null && $shared[$short] > 1 ? $short.'_'.substr($hash, 0, 8) : $short;
        }
    }

    /**
     * The stacks' `methods` option: per registered operation, a `name` for its primary method, `returns: raw`, or both.
     *
     * @param  list<string>  $registered
     * @return array<string, array{name?: string, returns?: string}>
     */
    private function overrides(array $registered): array
    {
        $overrides = $this->options['methods'] ?? [];
        if (! is_array($overrides)) {
            $this->refuse(UncoveredReason::MethodsOverride, 'The methods option is not a map of "VERB /path" to an override.');
        }

        $checked = [];
        foreach ($overrides as $key => $override) {
            $this->at = (string) $key;
            if (! in_array((string) $key, $registered, true)) {
                $this->refuse(UncoveredReason::MethodsOverride, 'A methods override names it, and the registry does not list it.');
            }
            if (! is_array($override) || $override === [] || array_diff(array_keys($override), ['name', 'returns']) !== []) {
                $this->refuse(UncoveredReason::MethodsOverride, 'A methods override holds name, returns, or both, and nothing else.');
            }
            if (array_key_exists('name', $override) && (! is_string($override['name']) || preg_match(self::IDENTIFIER, $override['name']) !== 1)) {
                $this->refuse(UncoveredReason::MethodsOverride, 'The name of a methods override is an identifier.');
            }
            if (array_key_exists('returns', $override) && $override['returns'] !== 'raw') {
                $this->refuse(UncoveredReason::MethodsOverride, 'The returns of a methods override can only be raw.');
            }
            $checked[(string) $key] = $override;
        }
        $this->at = null;

        return $checked;
    }

    /**
     * One operation as a request, with the plan the method hints are read against: one entry per argument, in the
     * order of the PHP request constructor, holding the constructor's name for it (`ctor`), the name the surface gives
     * it (`name`) and the wire key PHP records for it (`phpWire`).
     *
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>  $hint
     * @return array{0: Request, 1: list<array<string, mixed>>, 2: list<string>}
     */
    private function request(string $key, array $op, array $hint): array
    {
        $meta = (array) ($op['meta'] ?? []);
        foreach (self::MODEL_META as $metaKey) {
            if (! array_key_exists($metaKey, $meta)) {
                $this->refuse(UncoveredReason::ModelNotPolyglot, "Its meta has no {$metaKey}: the model did not come from the polyglot model source.");
            }
        }
        if (($meta['unnamedParameters'] ?? 0) !== 0) {
            $this->refuse(UncoveredReason::UnnamedParameter, 'The spec declares '.json_encode($meta['unnamedParameters']).' parameter(s) the model does not carry.');
        }

        $path = (string) $op['path'];
        preg_match_all(self::PLACEHOLDER, $path, $matches);
        $placeholders = array_values(array_unique($matches[1]));
        if (strpbrk((string) preg_replace(self::PLACEHOLDER, '', $path), '{}') !== false) {
            $this->refuse(UncoveredReason::PlaceholderWithoutParameter, 'Its path holds a brace the PHP generator does not read as a placeholder.');
        }

        $params = $this->parameters($op, $meta, $placeholders);
        $this->refuseStream($meta);
        // PHP gives a request its body trait, and with it a `body` property, when the model has a body for it.
        $hasBody = ($op['body'] ?? null) !== null;

        // Path arguments, in path order, which `parameters()` has found to be the spec's order too.
        $renames = (array) ($hint['pathParams'] ?? []);
        foreach (array_keys($renames) as $renamed) {
            if (! in_array((string) $renamed, $placeholders, true)) {
                $this->refuse(UncoveredReason::HintNamesNoArgument, "pathParams renames [{$renamed}], which the path does not interpolate.");
            }
        }
        $plan = [];
        foreach ($params as $param) {
            if (! $param['path']) {
                continue;
            }
            $type = $this->argumentType($param['type'], "the path argument [{$param['name']}]");
            if (! in_array($type->kind, [TypeKind::String, TypeKind::Uuid, TypeKind::Int, TypeKind::Enum], true)) {
                $this->refuse(UncoveredReason::ArgumentType, "The path argument [{$param['name']}] is {$type->describe()}; a path segment is a string, a uuid, an int or an enum.");
            }
            $ctor = (string) ($renames[$param['name']] ?? Str::camel($param['name']));
            $this->refuseReserved($ctor, "The path argument [{$param['name']}]", $hasBody);
            if (in_array($ctor, array_column($plan, 'ctor'), true)) {
                $this->refuse(UncoveredReason::ArgumentNameTwice, "Two path arguments are named [{$ctor}].");
            }
            $plan[] = $this->entry($ctor, $param['name'], $param['name'], $type, true, null, ArgLocation::Path, $param['doc']);
        }
        $pathNames = array_column($plan, 'ctor');

        // The body.
        $body = $op['body'] ?? null;
        $fields = $body === null ? [] : array_values((array) ($body['fields'] ?? []));
        $bodyWires = array_map(fn (array $field): string => (string) $field['name'], $fields);
        $kind = $this->bodyKind($body !== null, $meta, $hint);
        $defaults = (array) ($meta['parameterDefaults'] ?? []);
        $bodyPlan = [];
        $members = [];
        $fileCtor = null;

        if ($kind === BodyKind::Collapsed) {
            $name = (string) $hint['collapseBody'];
            $this->refuseReserved($name, 'The whole body', true);
            if (in_array($name, $pathNames, true)) {
                $this->refuse(UncoveredReason::CollapseNameTaken, "collapseBody names the body [{$name}], which is a path argument.");
            }
            $bodyPlan[] = $this->entry($name, '', null, SurfaceType::of(TypeKind::Json), false, [], ArgLocation::Body, null);
        } elseif ($kind !== BodyKind::None) {
            $file = $kind === BodyKind::Multipart && isset($meta['multipartFile']) ? (string) $meta['multipartFile'] : null;
            foreach ($fields as $field) {
                $wire = (string) $field['name'];
                $name = Str::camel($wire);
                if (in_array($name, self::SALOON_RESERVED, true)) {
                    $name .= 'Field';
                }
                $this->refuseReserved($name, $kind === BodyKind::Multipart ? "The multipart part [{$wire}]" : "The body member [{$wire}]", false);
                // A body member named as a path argument is not an argument: PHP sends the path argument's value again.
                if (in_array($name, $pathNames, true)) {
                    $members[] = [$wire, $name, true];

                    continue;
                }
                if (in_array($name, array_column($bodyPlan, 'ctor'), true)) {
                    $this->refuse(UncoveredReason::ArgumentNameTwice, "Two body members are the argument [{$name}]; the second is [{$wire}], and PHP would send the first one's value for both.");
                }

                // PHP looks an endpoint's accessor up by wire key, and the last argument with the key wins.
                if (in_array($wire, $placeholders, true)) {
                    $this->refuse(UncoveredReason::BodyWireIsPlaceholder, "The body argument [{$name}] is sent as [{$wire}], which the path interpolates from another argument.");
                }

                $node = (array) ($field['type'] ?? []);
                $optional = ($node['kind'] ?? null) === 'optional';
                $declared = array_key_exists($wire, $defaults);
                $location = $kind === BodyKind::Multipart ? ArgLocation::Part : ArgLocation::Body;

                if ($file !== null && $wire === $file) {
                    $fileCtor = $name;
                    $bodyPlan[] = $this->entry($name, $wire, $wire, SurfaceType::of(TypeKind::File), true, null, $location, $field['doc'] ?? null);
                    $members[] = [$wire, $name, false];

                    continue;
                }

                $type = $this->argumentType($node, "the body argument [{$wire}]");
                if ($kind === BodyKind::Multipart && ! self::isPartType($type)) {
                    $this->refuse(UncoveredReason::ArgumentType, "The multipart part [{$wire}] is {$type->describe()}; a part is a string, a number, a boolean, an enum, or a list of strings, numbers, enums or JSON values.");
                }
                // PHP writes a boolean part as '1' or '0' only where its constructor types it `bool`. One it types
                // `?bool` it hands to Saloon as it is, and Saloon refuses a boolean value: there is no wire form to copy.
                if ($kind === BodyKind::Multipart && $type->kind === TypeKind::Bool && ($optional || ($declared && $defaults[$wire] === null))) {
                    $this->refuse(UncoveredReason::ArgumentType, "The multipart part [{$wire}] is a boolean that may be left out; the PHP client sends that one as a boolean and not as '1' or '0', which its HTTP library refuses.");
                }
                $unset = $declared ? $defaults[$wire] : ($optional && $this->phpArray($node) ? [] : null);
                $bodyPlan[] = $this->entry($name, $wire, $wire, $type, ! $optional && ! $declared, $unset, $location, $field['doc'] ?? null);
                $members[] = [$wire, $name, false];
            }
            if ($file !== null && $fileCtor === null) {
                $this->refuse(UncoveredReason::MultipartFileMissing, "multipartFile names [{$file}], which is not a body argument.");
            }
            if ($fileCtor !== null && in_array('fileName', [...$pathNames, ...array_column($bodyPlan, 'ctor')], true)) {
                $this->refuse(UncoveredReason::ArgumentNameTwice, 'An argument is named [fileName], which the PHP request already uses for the name of the file.');
            }
        }

        // The query: plain parameters in spec order, then one argument per bracketed family.
        $taken = [...$pathNames, ...array_column($bodyPlan, 'ctor')];
        $queryPlan = [];
        $families = [];
        $dropped = [];
        foreach ($params as $param) {
            if ($param['path']) {
                continue;
            }
            $wire = $param['name'];
            if (preg_match(self::FAMILY, $wire, $m) === 1) {
                $accessor = Str::camel($m[1]);
                if (isset($families[$accessor]) && $families[$accessor]['prefix'] !== $m[1]) {
                    $this->refuse(UncoveredReason::FamilyNameTaken, "The query families [{$families[$accessor]['prefix']}] and [{$m[1]}] are both the argument [{$accessor}].");
                }
                $families[$accessor] ??= ['prefix' => $m[1], 'facets' => []];
                $families[$accessor]['facets'][] = $m[2];

                continue;
            }

            // PHP has no argument for these two, so no client sends them. They are listed, never silent.
            $name = Str::camel($wire);
            if (preg_match(self::IDENTIFIER, $name) !== 1) {
                $dropped[] = new DroppedParameter($wire, DroppedReason::NotAnIdentifier);

                continue;
            }
            if (in_array($name, $taken, true)) {
                $dropped[] = new DroppedParameter($wire, DroppedReason::NameTaken);

                continue;
            }

            $this->refuseReserved($name, "The query argument [{$wire}]", $hasBody);
            $type = $this->argumentType($param['type'], "the query argument [{$wire}]");
            if (! self::isQueryType($type)) {
                $this->refuse(UncoveredReason::ArgumentType, "The query argument [{$wire}] is {$type->describe()}; a query value is a string, a number, a boolean, an enum, or a list of those.");
            }
            $unset = array_key_exists($wire, $defaults) ? $defaults[$wire] : ($this->phpArray($param['type']) ? [] : null);
            $queryPlan[] = $this->entry($name, $wire, $wire, $type, false, $unset, ArgLocation::Query, $param['doc']);
            $taken[] = $name;
        }
        foreach ($families as $accessor => $family) {
            $this->refuseReserved((string) $accessor, "The query family [{$family['prefix']}]", $hasBody);
            if (in_array($accessor, $taken, true)) {
                $this->refuse(UncoveredReason::FamilyNameTaken, "The query family [{$family['prefix']}] would be the argument [{$accessor}], which the request already has.");
            }
            $facets = array_values(array_unique($family['facets']));
            sort($facets);
            $queryPlan[] = $this->entry(
                $accessor, $family['prefix'], $family['prefix'].'[]', new SurfaceType(TypeKind::MapOf, SurfaceType::of(TypeKind::String)),
                false, [], ArgLocation::QueryFamily, 'Keyed by facet: '.implode(', ', $facets).'.', $facets,
            );
        }

        // Names: the name a PHP caller writes on the primary method, which `resource.parameters` may change.
        $plan = [...$plan, ...$bodyPlan, ...$queryPlan];
        $resource = (array) ($hint['resource'] ?? []);
        $names = [];
        foreach ($plan as $index => $entry) {
            $name = $this->facadeName($entry, $resource, $bodyWires) ?? $entry['ctor'];
            foreach ([$entry['ctor'], $name] as $candidate) {
                if (preg_match(self::IDENTIFIER, $candidate) !== 1) {
                    $this->refuse(UncoveredReason::ArgumentNameNotIdentifier, "The argument for [{$entry['wire']}] would be named [{$candidate}], which is not an identifier.");
                }
            }
            $folded = self::fold($name);
            if (isset($names[$folded])) {
                $this->refuse(UncoveredReason::ArgumentNameTwice, "The arguments [{$names[$folded]}] and [{$name}] are one name in Go or Rust.");
            }
            $names[$folded] = $name;
            $plan[$index]['name'] = $name;
        }
        $nameOf = array_column($plan, 'name', 'ctor');

        $args = ['path' => [], 'body' => [], 'query' => []];
        foreach ($plan as $entry) {
            $group = match ($entry['location']) {
                ArgLocation::Path => 'path',
                ArgLocation::Body, ArgLocation::Part => 'body',
                default => 'query',
            };
            $args[$group][] = new Arg($entry['name'], $entry['wire'], $entry['type'], $entry['required'], $entry['unset'], $entry['location'], $entry['doc'], $entry['facets']);
        }

        $request = new Request(
            $key,
            (string) $op['method'],
            $path,
            (new SdkNaming)->classNameFor($op),
            $args['path'],
            $args['query'],
            new Body(
                $kind,
                $args['body'],
                array_map(fn (array $member): BodyMember => new BodyMember($member[0], (string) $nameOf[$member[1]], $member[2]), $members),
                $fileCtor === null ? null : (string) $nameOf[$fileCtor],
            ),
            $dropped,
        );

        return [$request, $plan, $bodyWires];
    }

    /**
     * The operation's parameters, each found to be where the spec and the path both say it is.
     *
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>  $meta
     * @param  list<string>  $placeholders
     * @return list<array{name: string, type: array<string, mixed>, doc: ?string, path: bool}>
     */
    private function parameters(array $op, array $meta, array $placeholders): array
    {
        $params = array_values((array) ($op['params'] ?? []));
        $locations = $meta['parameterLocations'];
        if (! is_array($locations) || count($locations) !== count($params)) {
            $this->refuse(UncoveredReason::ModelNotPolyglot, 'Its meta.parameterLocations does not have one entry for each parameter.');
        }
        $locations = array_values($locations);

        $read = [];
        $seen = [];
        foreach ($params as $index => $param) {
            $name = (string) ($param['name'] ?? '');
            if ($name === '') {
                $this->refuse(UncoveredReason::UnnamedParameter, 'One of its parameters has no name.');
            }
            $location = $locations[$index];
            if (! is_array($location) || ($location['name'] ?? null) !== $name) {
                $this->refuse(UncoveredReason::ModelNotPolyglot, "Its meta.parameterLocations does not name the parameter [{$name}] at its position.");
            }
            $in = $location['in'] ?? null;
            if ($in === 'header' || $in === 'cookie') {
                $this->refuse(UncoveredReason::HeaderOrCookieParameter, "The parameter [{$name}] is sent in a {$in}.");
            }
            if ($in !== 'path' && $in !== 'query') {
                $this->refuse(UncoveredReason::ModelNotPolyglot, "Its meta.parameterLocations places the parameter [{$name}] nowhere the spec allows.");
            }
            if (isset($seen[$name])) {
                $this->refuse(UncoveredReason::ParameterNameTwice, "Two of its parameters are named [{$name}].");
            }
            $seen[$name] = true;

            $isPath = in_array($name, $placeholders, true);
            if ($isPath !== ($in === 'path')) {
                $this->refuse(UncoveredReason::LocationDisagrees, $isPath
                    ? "The path interpolates [{$name}] and the spec sends it in the query."
                    : "The spec sends [{$name}] in the path, which does not interpolate it.");
            }
            $read[] = ['name' => $name, 'type' => (array) ($param['type'] ?? []), 'doc' => isset($param['doc']) ? (string) $param['doc'] : null, 'path' => $isPath];
        }

        foreach ($placeholders as $placeholder) {
            if (! isset($seen[$placeholder])) {
                $this->refuse(UncoveredReason::PlaceholderWithoutParameter, "Its path interpolates [{$placeholder}] and no parameter has that name.");
            }
        }
        $specOrder = array_column(array_filter($read, fn (array $param): bool => $param['path']), 'name');
        if ($specOrder !== $placeholders) {
            $this->refuse(UncoveredReason::PathOrder, 'The spec lists its path parameters as ['.implode(', ', $specOrder).'] and the path has them as ['.implode(', ', $placeholders).'].');
        }

        return $read;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function refuseStream(array $meta): void
    {
        if ($meta['streamEvents'] === null) {
            $this->refuse(UncoveredReason::Stream, 'The host had no route to read for it, so nothing says whether it streams.');
        }
        if ($meta['streamEvents'] !== []) {
            $this->refuse(UncoveredReason::Stream, 'Its route declares a stream.');
        }
        foreach ((array) $meta['responseContent'] as $status => $media) {
            if (in_array(self::MEDIA_STREAM, (array) $media, true)) {
                $this->refuse(UncoveredReason::Stream, "Its {$status} response is ".self::MEDIA_STREAM.'.');
            }
        }
    }

    /**
     * PHP gives a request a body when the model has one, and a multipart body when `meta.multipart` is set. The spec
     * must list the media type that body is sent as, and no media type the contract does not cover.
     *
     * @param  array<string, mixed>  $meta
     * @param  array<string, mixed>  $hint
     */
    private function bodyKind(bool $hasBody, array $meta, array $hint): BodyKind
    {
        $content = $meta['requestContent'];
        if (! is_array($content)) {
            $this->refuse(UncoveredReason::ModelNotPolyglot, 'Its meta.requestContent is not a list of media types.');
        }
        foreach ($content as $media) {
            if ($media !== self::MEDIA_JSON && $media !== self::MEDIA_MULTIPART) {
                $this->refuse(UncoveredReason::RequestMediaType, 'It accepts a ['.json_encode($media, JSON_UNESCAPED_SLASHES).'] body; the contract covers '.self::MEDIA_JSON.' and '.self::MEDIA_MULTIPART.'.');
            }
        }

        if (! $hasBody) {
            if ($content !== []) {
                $this->refuse(UncoveredReason::RequestMediaType, 'The spec declares a request body ('.implode(', ', $content).') and the model has none for it, so PHP sends none.');
            }

            return BodyKind::None;
        }
        if (! empty($meta['multipart'])) {
            if (isset($hint['collapseBody'])) {
                $this->refuse(UncoveredReason::CollapsedMultipart, 'collapseBody is set and its body is multipart.');
            }
            if (! in_array(self::MEDIA_MULTIPART, $content, true)) {
                $this->refuse(UncoveredReason::RequestMediaType, 'PHP sends its body as '.self::MEDIA_MULTIPART.', which the spec does not list.');
            }

            return BodyKind::Multipart;
        }
        if (! in_array(self::MEDIA_JSON, $content, true)) {
            $this->refuse(UncoveredReason::RequestMediaType, 'PHP sends its body as '.self::MEDIA_JSON.', which the spec does not list.');
        }

        return isset($hint['collapseBody']) ? BodyKind::Collapsed : BodyKind::Json;
    }

    /**
     * @param  list<string>  $facets
     * @return array<string, mixed>
     */
    private function entry(string $ctor, string $wire, ?string $phpWire, SurfaceType $type, bool $required, mixed $unset, ArgLocation $location, ?string $doc, array $facets = []): array
    {
        return [
            'ctor' => $ctor, 'name' => $ctor, 'wire' => $wire, 'phpWire' => $phpWire, 'type' => $type, 'required' => $required,
            'unset' => $unset, 'location' => $location, 'doc' => $doc === null ? null : (string) $doc, 'facets' => $facets,
        ];
    }

    /**
     * The name a resource method gives an argument, or null when the method has no parameter for it: it binds the
     * argument, or its resource-level `body` hint takes the value from one payload array.
     *
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $options
     * @param  list<string>  $bodyWires
     */
    private function facadeName(array $entry, array $options, array $bodyWires): ?string
    {
        if (array_key_exists($entry['ctor'], (array) ($options['bind'] ?? []))) {
            return null;
        }
        if (isset($options['body']) && $entry['phpWire'] !== null && in_array($entry['phpWire'], $bodyWires, true)) {
            return null;
        }

        return (string) (((array) ($options['parameters'] ?? []))[$entry['ctor']] ?? $entry['ctor']);
    }

    /**
     * The methods of one request: its primary method, then one per `variants` entry.
     *
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>  $hint
     * @param  list<array<string, mixed>>  $plan
     * @param  list<string>  $bodyWires
     * @param  array{name?: string, returns?: string}  $override
     * @return list<Method>
     */
    private function methods(string $domain, array $op, array $hint, Request $request, array $plan, array $bodyWires, array $override): array
    {
        $resource = (array) ($hint['resource'] ?? []);
        $data = (array) ($this->options['data'] ?? []);
        $component = ($op['returns']['kind'] ?? null) === 'ref' ? (string) ($op['returns']['ref'] ?? '') : null;
        $refusals = $this->refusals($op);
        $nameOf = array_column($plan, 'name', 'ctor');
        $fileCtor = array_search($request->body->fileArg, $nameOf, true);
        $rawReturns = ($override['returns'] ?? null) === 'raw';

        $methods = [];
        $returnsComponent = false;
        foreach ([$resource, ...array_values((array) ($resource['variants'] ?? []))] as $index => $options) {
            $options = (array) $options;

            foreach (array_keys((array) ($options['bind'] ?? [])) as $ctor) {
                if (! isset($nameOf[$ctor]) || ($request->body->fileArg !== null && $ctor === $fileCtor)) {
                    $this->refuse(UncoveredReason::HintNamesNoArgument, "bind names [{$ctor}], which is not an argument a method can fix.");
                }
            }
            foreach (array_keys((array) ($options['parameters'] ?? [])) as $ctor) {
                // `fileName` is a parameter of the PHP request only: the surface's file argument carries its own name.
                if (! isset($nameOf[$ctor]) && ! ($request->body->fileArg !== null && $ctor === 'fileName')) {
                    $this->refuse(UncoveredReason::HintNamesNoArgument, "parameters renames [{$ctor}], which is not an argument of the request.");
                }
            }
            if ($index > 0) {
                foreach ($plan as $entry) {
                    $name = $this->facadeName($entry, $options, $bodyWires);
                    if ($name !== null && $name !== $entry['name']) {
                        $this->refuse(UncoveredReason::VariantRenamesArgument, "Its variant {$index} names the argument [{$entry['name']}] as [{$name}]; every method of a request names an argument the same way.");
                    }
                }
            }

            $raw = (string) ($options['raw'] ?? Str::camel($request->name));
            if (isset($options['result'])) {
                $name = (string) ($options['typed'] ?? self::typedName($raw, $domain));
                $returns = $this->projection($options['result']);
            } else {
                // PHP writes a typed method when the hint names an adapter or the host maps the returned component.
                if (($options['adapter'] ?? null) === null && ($component === null || ! isset($data[$component]))) {
                    if (isset($options['typed']) || ! empty($options['typedAliases'])) {
                        $this->refuse(UncoveredReason::TypedNameWithoutTypedMethod, 'Its hint names a typed method, and PHP has none: there is no result hint, no adapter, and no data entry for what it returns.');
                    }
                    $name = $raw;
                } else {
                    $name = (string) ($options['typed'] ?? self::typedName($raw, $domain));
                }
                $record = $this->returnedRecord($component);
                if ($record === null) {
                    $returns = new Returns(ReturnsKind::Raw);
                } else {
                    $returnsComponent = true;
                    // The override is applied before the record is reached: a raw return reaches nothing.
                    $returns = $rawReturns ? new Returns(ReturnsKind::Raw) : $this->recordReturn($op, $record);
                }
            }
            if ($index === 0 && isset($override['name'])) {
                $name = $override['name'];
            }

            $binds = [];
            foreach ((array) ($options['bind'] ?? []) as $ctor => $constant) {
                $binds[(string) $nameOf[$ctor]] = $constant;
            }
            $methods[] = new Method($name, $request, $binds, $returns, $refusals, (string) ($op['doc'] ?? ''));
        }

        if ($rawReturns && ! $returnsComponent) {
            $this->refuse(UncoveredReason::MethodsOverride, 'Its methods override sets returns: raw, and no method of it returns a component.');
        }

        return $methods;
    }

    /**
     * The typed method name PHP derives when the hint names none: the raw name without a trailing singular of the
     * domain (`getComposition` is `get` in `Compositions`), otherwise the raw name with `Typed`.
     */
    private static function typedName(string $raw, string $domain): string
    {
        $suffix = Str::studly(Str::singular($domain));
        if ($suffix !== '' && str_ends_with($raw, $suffix) && $raw !== Str::camel($suffix)) {
            $trimmed = Str::camel(substr($raw, 0, -strlen($suffix)));
            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        return $raw.'Typed';
    }

    private function projection(mixed $result): Returns
    {
        if (! is_array($result)) {
            $this->refuse(UncoveredReason::ResultType, 'Its result hint is not a map.');
        }
        $type = $result['type'] ?? 'array';
        if ($type !== 'array' && $type !== 'string') {
            $this->refuse(UncoveredReason::ResultType, 'Its result hint has the type ['.json_encode($type).']; PHP projects array and string only.');
        }
        $path = $result['path'] ?? null;
        if ($path !== null && (! is_string($path) || $path === '')) {
            $this->refuse(UncoveredReason::ResultType, 'The path of its result hint is not a non-empty string.');
        }
        $required = $result['required'] ?? [];
        if (! is_array($required) || array_filter($required, fn (mixed $member): bool => ! is_string($member) || $member === '') !== []) {
            $this->refuse(UncoveredReason::ResultType, 'The required members of its result hint are not all non-empty strings.');
        }

        return new Returns($type === 'string' ? ReturnsKind::String : ReturnsKind::Json, null, $path, array_values($required));
    }

    /**
     * The record an operation's response is, or null where it is none: no response, an enum, an alias of anything but
     * a record. Naming it reaches nothing, so a method that returns the raw response can be told to have one.
     */
    private function returnedRecord(?string $component): ?string
    {
        if ($component === null) {
            return null;
        }
        if (! isset($this->records[$component]) && ! isset($this->enums[$component]) && ! isset($this->aliases[$component])) {
            $this->refuse(UncoveredReason::DanglingReference, "It returns [{$component}], which the model does not have.");
        }

        return $this->recordOf(['kind' => 'ref', 'ref' => $component]);
    }

    /**
     * The return of a method that returns the record, which reaches it and every type its fields name.
     *
     * @param  array<string, mixed>  $op
     */
    private function recordReturn(array $op, string $record): Returns
    {
        $this->reachRecord($record);

        return new Returns(empty($op['returnsMany']) ? ReturnsKind::Record : ReturnsKind::RecordList, $this->typeNames[$record]);
    }

    /**
     * The refusals the operation declares (`meta.errors`). Every method of the operation carries them.
     *
     * @param  array<string, mixed>  $op
     * @return list<Refusal>
     */
    private function refusals(array $op): array
    {
        $refusals = [];
        foreach ((array) ($op['meta']['errors'] ?? []) as $status => $declared) {
            if (! is_array($declared) || ! is_string($declared['ref'] ?? null)) {
                continue;
            }
            $required = array_values(array_filter((array) ($declared['required'] ?? []), 'is_string'));
            if (array_diff($required, self::GENERIC_ERROR_KEYS) === []) {
                $this->refuse(UncoveredReason::GenericRefusal, "Its {$status} refusal [{$declared['ref']}] requires no member but generic error keys, so no response could be told to be one.");
            }
            $record = $this->recordOf(['kind' => 'ref', 'ref' => $declared['ref']]);
            if ($record === null) {
                $this->refuse(UncoveredReason::DanglingReference, "Its {$status} refusal names [{$declared['ref']}], which is not a record of the model.");
            }
            $this->reachRecord($record);
            $this->refusalTypes[$this->typeNames[$record]] = true;
            $refusals[] = new Refusal((string) $status, $this->typeNames[$record], $required);
        }

        return $refusals;
    }

    /**
     * An argument's type, without an outer `optional`. PHP gives an argument a scalar type only for a string, a uuid,
     * an int, a float, a bool and an enum reference, and an array type for everything else; an argument the model
     * resolves to a scalar some other way (a literal, an alias) is one a PHP caller cannot pass, so it is refused.
     *
     * @param  array<string, mixed>  $node
     */
    private function argumentType(array $node, string $what): SurfaceType
    {
        $type = $this->convert($node)->required();
        if ($type->kind->isScalar() && $this->phpArray($node)) {
            $this->refuse(UncoveredReason::ArgumentType, ucfirst($what)." is {$type->describe()} through a literal or an alias, which the PHP client types as an array.");
        }

        return $type;
    }

    /**
     * Whether the PHP generator types this as `array`: it does for everything but the five scalar primitives and a
     * reference to a string or int enum. An optional argument of an array type is `[]` when unset, never null.
     *
     * @param  array<string, mixed>  $node
     */
    private function phpArray(array $node): bool
    {
        $inner = ($node['kind'] ?? null) === 'optional' ? (array) ($node['inner'] ?? []) : $node;

        return match ($inner['kind'] ?? null) {
            'primitive' => ! in_array($inner['primitive'] ?? null, ['string', 'uuid', 'int', 'float', 'bool'], true),
            'ref' => ! in_array($this->enums[(string) ($inner['ref'] ?? '')]['backing'] ?? null, ['string', 'int'], true),
            default => true,
        };
    }

    private static function isQueryType(SurfaceType $type): bool
    {
        return $type->kind->isScalar() || ($type->kind === TypeKind::ListOf && $type->inner !== null && $type->inner->kind->isScalar());
    }

    private static function isPartType(SurfaceType $type): bool
    {
        if ($type->kind->isScalar()) {
            return true;
        }
        $element = $type->kind === TypeKind::ListOf ? $type->inner : null;

        return $element !== null && $element->kind !== TypeKind::Bool && ($element->kind->isScalar() || $element->kind === TypeKind::Json);
    }

    /**
     * A model type in neutral form (contract section 5). Converting a type reaches every record and enum it names.
     *
     * @param  array<string, mixed>  $node
     * @param  bool  $boxed  whether the record this resolves to closes a reference cycle
     * @param  list<string>  $following  the aliases being followed, so an alias that names itself ends as untyped JSON
     */
    private function convert(array $node, bool $boxed = false, array $following = []): SurfaceType
    {
        switch ((string) ($node['kind'] ?? '')) {
            case 'primitive':
                return SurfaceType::of(self::PRIMITIVES[(string) ($node['primitive'] ?? '')] ?? TypeKind::Json);

            case 'optional':
                $inner = $this->convert((array) ($node['inner'] ?? []), $boxed, $following);

                return $inner->kind === TypeKind::Optional ? $inner : new SurfaceType(TypeKind::Optional, $inner);

            case 'list':
                return new SurfaceType(TypeKind::ListOf, $this->convert((array) ($node['inner'] ?? []), false, $following));

            case 'map':
                return new SurfaceType(TypeKind::MapOf, $this->convert((array) ($node['value'] ?? []), false, $following));

            case 'ref':
                $ref = (string) ($node['ref'] ?? '');
                if (isset($this->records[$ref])) {
                    $this->reachRecord($ref);

                    return new SurfaceType(TypeKind::Record, null, $this->typeNames[$ref], $boxed);
                }
                if (isset($this->enums[$ref])) {
                    if (! in_array($this->enums[$ref]['backing'] ?? null, ['string', 'int'], true)) {
                        return SurfaceType::of(TypeKind::Json);
                    }
                    $this->reached[$ref] ??= (string) $this->at;

                    return new SurfaceType(TypeKind::Enum, null, $this->typeNames[$ref]);
                }
                if (isset($this->aliases[$ref])) {
                    return in_array($ref, $following, true)
                        ? SurfaceType::of(TypeKind::Json)
                        : $this->convert((array) ($this->aliases[$ref]['type'] ?? []), $boxed, [...$following, $ref]);
                }
                $this->refuse(UncoveredReason::DanglingReference, "A type it reaches references [{$ref}], which the model does not have.");

                // no break: refuse() never returns.
            case 'literal':
                $literal = $node['literal'] ?? null;

                return SurfaceType::of(match (true) {
                    is_string($literal) => TypeKind::String,
                    is_int($literal) => TypeKind::Int,
                    is_float($literal) => TypeKind::Float,
                    is_bool($literal) => TypeKind::Bool,
                    default => TypeKind::Json,
                });

            default:
                // A union, an intersection, an external type and an unnamed record are untyped JSON in version 1.
                return SurfaceType::of(TypeKind::Json);
        }
    }

    private function reachRecord(string $record): void
    {
        if (isset($this->reached[$record])) {
            return;
        }
        $this->reached[$record] = (string) $this->at;
        foreach ((array) ($this->records[$record]['fields'] ?? []) as $field) {
            $this->convert((array) ($field['type'] ?? []));
        }
    }

    /**
     * The record a type is, directly or through `optional` and aliases; null for anything else. A list and a map are
     * not direct: Go and Rust hold their elements on the heap, so a cycle through one needs no pointer.
     *
     * @param  array<string, mixed>  $node
     * @param  list<string>  $following
     */
    private function recordOf(array $node, array $following = []): ?string
    {
        $kind = $node['kind'] ?? null;
        if ($kind === 'optional') {
            return $this->recordOf((array) ($node['inner'] ?? []), $following);
        }
        if ($kind !== 'ref') {
            return null;
        }
        $ref = (string) ($node['ref'] ?? '');
        if (isset($this->records[$ref])) {
            return $ref;
        }
        if (isset($this->aliases[$ref]) && ! in_array($ref, $following, true)) {
            return $this->recordOf((array) ($this->aliases[$ref]['type'] ?? []), [...$following, $ref]);
        }

        return null;
    }

    /**
     * The emitted records and enums, in model order, with the collisions Go and Rust would have.
     *
     * @return array{0: list<RecordType>, 1: list<EnumType>}
     */
    private function types(): array
    {
        $closing = $this->closingFields();
        $types = [];
        $enums = [];
        $names = [];

        foreach ($this->records as $name => $record) {
            $name = (string) $name;
            if (! isset($this->reached[$name])) {
                continue;
            }
            $this->at = $this->reached[$name];
            $this->claimTypeName($names, $name);

            $fields = [];
            $folded = [];
            foreach ((array) ($record['fields'] ?? []) as $field) {
                $wire = (string) $field['name'];
                $fold = self::fold($wire);
                if ($fold === '' || isset($folded[$fold])) {
                    $this->refuse(UncoveredReason::FieldNameTwice, $fold === ''
                        ? "The field [{$wire}] of [{$name}], which it reaches, has no letter or digit to be named by."
                        : "The fields [{$folded[$fold]}] and [{$wire}] of [{$name}], which it reaches, are one name in Go or Rust.");
                }
                $folded[$fold] = $wire;
                $fields[] = new RecordField($wire, $this->convert((array) ($field['type'] ?? []), isset($closing[$name][$wire])), isset($field['doc']) ? (string) $field['doc'] : null);
            }
            $types[] = new RecordType($this->typeNames[$name], $name, $fields, isset($record['doc']) ? (string) $record['doc'] : null);
        }

        foreach ($this->enums as $name => $enum) {
            $name = (string) $name;
            if (! isset($this->reached[$name]) || isset($this->records[$name])) {
                continue;
            }
            $this->at = $this->reached[$name];
            $this->claimTypeName($names, $name);

            $cases = [];
            $folded = [];
            foreach ((array) ($enum['cases'] ?? []) as $case) {
                $value = is_array($case) ? ($case['value'] ?? $case['name'] ?? '') : $case;
                $fold = self::fold((string) $value);
                if ($fold === '' || isset($folded[$fold])) {
                    $this->refuse(UncoveredReason::EnumCaseTwice, $fold === ''
                        ? 'The case ['.json_encode($value)."] of [{$name}], which it reaches, has no letter or digit to be named by."
                        : "The cases [{$folded[$fold]}] and [{$value}] of [{$name}], which it reaches, are one name in Go or Rust.");
                }
                $folded[$fold] = (string) $value;
                $cases[] = is_int($value) ? $value : (string) $value;
            }
            $enums[] = new EnumType($this->typeNames[$name], $name, (string) $enum['backing'], $cases);
        }
        $this->at = null;

        return [$types, $enums];
    }

    /**
     * @param  array<string, string>  $names  folded type name to the component that has it
     */
    private function claimTypeName(array &$names, string $component): void
    {
        $folded = self::fold($this->typeNames[$component]);
        if (isset($names[$folded])) {
            $this->refuse(UncoveredReason::TypeNameTwice, "The components [{$names[$folded]}] and [{$component}], which it reaches, are both the type [{$this->typeNames[$component]}] in Go or Rust.");
        }
        $names[$folded] = $component;
    }

    /**
     * The record fields that close a reference cycle: record to field name. A depth-first walk of the reached
     * records in model order, each record's fields in order; a field that leads back to a record still being walked
     * closes a cycle. Marking every such field leaves no cycle, and the same model always marks the same fields.
     *
     * @return array<string, array<string, true>>
     */
    private function closingFields(): array
    {
        $state = [];
        $closing = [];
        $walk = function (string $record) use (&$walk, &$state, &$closing): void {
            $state[$record] = 'walking';
            foreach ((array) ($this->records[$record]['fields'] ?? []) as $field) {
                $target = $this->recordOf((array) ($field['type'] ?? []));
                if ($target === null) {
                    continue;
                }
                if (($state[$target] ?? null) === 'walking') {
                    $closing[$record][(string) $field['name']] = true;
                } elseif (! isset($state[$target])) {
                    $walk($target);
                }
            }
            $state[$record] = 'done';
        };
        foreach (array_keys($this->records) as $record) {
            if (isset($this->reached[(string) $record]) && ! isset($state[(string) $record])) {
                $walk((string) $record);
            }
        }

        return $closing;
    }

    /**
     * Go has one package for every service, so a request's input is `<Domain><Request.name>Input` there. It must not
     * be an emitted type's name.
     *
     * @param  list<Service>  $services
     * @param  list<RecordType>  $types
     * @param  list<EnumType>  $enums
     */
    private function checkInputNames(array $services, array $types, array $enums): void
    {
        $typeNames = [];
        foreach ([...$types, ...$enums] as $type) {
            $typeNames[self::fold($type->name)] = $type->source;
        }
        foreach ($services as $service) {
            foreach ($service->requests() as $request) {
                $input = $service->domain.$request->name.'Input';
                if ($request->hasInput() && isset($typeNames[self::fold($input)])) {
                    $this->at = $request->key;
                    $this->refuse(UncoveredReason::InputNameIsTypeName, "Its Go input would be [{$input}], which is the type of the component [{$typeNames[self::fold($input)]}].");
                }
            }
        }
    }

    /** What is left of a name once Go or Rust has cased it: its letters and digits, in lower case. */
    private static function fold(string $name): string
    {
        return strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $name));
    }

    /**
     * The PHP generator keeps eight names for its HTTP library's request and renames a body member that has one.
     * It renames nothing else, so any other argument with one of them is a PHP property the request already has:
     * there is no PHP request to match, and the name PHP ends up with is not decided.
     */
    private function refuseReserved(string $name, string $what, bool $hasBody): void
    {
        if (in_array($name, self::SALOON_DECLARED, true) || ($name === 'body' && $hasBody)) {
            $this->refuse(UncoveredReason::ReservedArgumentName, "{$what} would be the PHP property [{$name}], which its HTTP library's request declares and the PHP generator does not rename there.");
        }
    }

    private function refuse(UncoveredReason $reason, string $detail): never
    {
        throw new UncoveredShape($reason, $this->at, $detail);
    }
}
