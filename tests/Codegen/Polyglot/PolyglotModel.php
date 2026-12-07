<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot;

use Illuminate\Support\Str;
use Rushing\Codegen\Model\CodegenModel;
use Rushing\Codegen\Model\Field;
use Rushing\Codegen\Model\Primitive;
use Rushing\Codegen\Model\RecordType;
use Rushing\Codegen\Model\Type;
use Splicewire\Beam\Codegen\SplicewireClientGenerator;

/**
 * Builds a small SDK model the way the polyglot model source hands one to a generator: `CodegenModel::toArray()`,
 * with the four `meta` keys that source writes on every operation (where each parameter travels, the request and
 * response media types, the declared stream events). A test states only what its case is about; the rest is filled
 * in so that the model is one the resolver describes.
 *
 * The same array feeds {@see \Splicewire\Beam\Codegen\Polyglot\SurfaceResolver} and, through {@see phpClient()},
 * the real PHP generator, so a constructed case compares the two the way the fixture does.
 */
final class PolyglotModel
{
    public const JSON = 'application/json';

    public const MULTIPART = 'multipart/form-data';

    private CodegenModel $model;

    private function __construct()
    {
        $this->model = new CodegenModel;
    }

    public static function make(): self
    {
        return new self;
    }

    /**
     * @param  array<string, Type>  $fields  wire name to type
     */
    public function record(string $name, array $fields): self
    {
        $this->model->record($name, function (RecordType $record) use ($fields): void {
            foreach ($fields as $field => $type) {
                $record->field((string) $field, $type);
            }
        });

        return $this;
    }

    /**
     * @param  list<string|int>  $cases
     */
    public function enum(string $name, array $cases, Primitive $backing = Primitive::String): self
    {
        $this->model->enum($name, $cases, $backing);

        return $this;
    }

    public function alias(string $name, Type $type): self
    {
        $this->model->alias($name, $type);

        return $this;
    }

    /**
     * @param  string  $key  `"VERB /path"`, as the registry names an operation
     * @param  list<array{0: string, 1: string, 2: Type}>  $params  {@see path()} and {@see query()} entries, in the spec's order
     * @param  array<string, Type>|null  $body  wire name to type; null for an operation without a body
     * @param  array<string, mixed>  $meta  replaces the filled-in key of the same name
     */
    public function operation(string $key, array $params = [], ?array $body = null, ?Type $returns = null, bool $many = false, array $meta = [], ?string $doc = null): self
    {
        [$method, $path] = explode(' ', $key, 2);

        $record = null;
        if ($body !== null) {
            $record = new RecordType('Body');
            foreach ($body as $field => $type) {
                $record->field((string) $field, $type);
            }
        }

        $this->model->operation(
            name: Str::camel(strtolower($method).' '.trim((string) preg_replace('/[^A-Za-z0-9]+/', ' ', $path))),
            method: $method,
            path: $path,
            returns: $returns,
            returnsMany: $many,
            doc: $doc,
            methods: [$method],
            meta: array_replace([
                'parameterLocations' => array_map(fn (array $param): array => ['name' => $param[0], 'in' => $param[1]], $params),
                'requestContent' => $body === null ? [] : [empty($meta['multipart']) ? self::JSON : self::MULTIPART],
                'responseContent' => ['200' => [self::JSON]],
                'streamEvents' => [],
            ], $meta),
            params: array_map(fn (array $param): Field => new Field($param[0], $param[2]), $params),
            body: $record,
        );

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->model->toArray();
    }

    /**
     * The PHP client the real generator writes from this model: file path to source.
     *
     * @param  array<string, mixed>  $options  `domains` and whatever hints the case is about
     * @return array<string, string>
     */
    public function phpClient(array $options): array
    {
        return self::generate($this->toArray(), $options);
    }

    /**
     * @param  array<string, mixed>  $model
     * @param  array<string, mixed>  $options
     * @return array<string, string>
     */
    public static function generate(array $model, array $options): array
    {
        return (new SplicewireClientGenerator)->invoke([
            'model' => $model,
            'options' => $options + ['namespace' => 'Splicewire\\Client', 'base_url' => 'https://app.splicewire.test'],
        ])['files'];
    }

    /**
     * @return array{0: string, 1: string, 2: Type}
     */
    public static function path(string $name, ?Type $type = null): array
    {
        return [$name, 'path', $type ?? self::string()];
    }

    /**
     * A query parameter; an optional string unless the case gives a type.
     *
     * @return array{0: string, 1: string, 2: Type}
     */
    public static function query(string $name, ?Type $type = null): array
    {
        return [$name, 'query', $type ?? self::optional(self::string())];
    }

    /**
     * @return array{0: string, 1: string, 2: Type}
     */
    public static function param(string $name, string $in, ?Type $type = null): array
    {
        return [$name, $in, $type ?? self::string()];
    }

    public static function string(): Type
    {
        return Type::primitive(Primitive::String);
    }

    public static function int(): Type
    {
        return Type::primitive(Primitive::Int);
    }

    public static function bool(): Type
    {
        return Type::primitive(Primitive::Bool);
    }

    public static function json(): Type
    {
        return Type::primitive(Primitive::Json);
    }

    public static function optional(Type $inner): Type
    {
        return Type::optional($inner);
    }

    public static function listOf(Type $inner): Type
    {
        return Type::listOf($inner);
    }

    public static function ref(string $name): Type
    {
        return Type::ref($name);
    }
}
