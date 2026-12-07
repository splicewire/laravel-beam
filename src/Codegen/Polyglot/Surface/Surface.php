<?php

namespace Splicewire\Beam\Codegen\Polyglot\Surface;

/**
 * The language-neutral description of the client: everything the Go emitter, the Rust emitter and the wire corpus
 * read, and the only thing they read (contract section 2). {@see \Splicewire\Beam\Codegen\Polyglot\SurfaceResolver}
 * builds it from the model and the options.
 */
final readonly class Surface
{
    /**
     * @param  list<Service>  $services  in registry order
     * @param  list<RecordType>  $types  every record an argument, a return or a refusal reaches, in model order
     * @param  list<EnumType>  $enums  every enum those reach, in model order
     * @param  list<string>  $refusals  the emitted type names that are refusals, each once, in the order first declared
     */
    public function __construct(
        public int $contract,
        public array $services,
        public array $types,
        public array $enums,
        public array $refusals,
    ) {}

    /**
     * @return list<Request>
     */
    public function requests(): array
    {
        return array_merge(...array_map(fn (Service $service): array => $service->requests(), $this->services));
    }

    /**
     * @return list<Method>
     */
    public function methods(): array
    {
        return array_merge(...array_map(fn (Service $service): array => $service->methods, $this->services));
    }

    public function service(string $domain): ?Service
    {
        foreach ($this->services as $service) {
            if ($service->domain === $domain) {
                return $service;
            }
        }

        return null;
    }

    public function enum(string $name): ?EnumType
    {
        foreach ($this->enums as $enum) {
            if ($enum->name === $name) {
                return $enum;
            }
        }

        return null;
    }

    /**
     * The numbers each stack's manifest records (contract section 8). An untyped field is a field of an emitted
     * record whose type is, or holds at any depth, untyped JSON. A dropped parameter is a query parameter of a
     * registered operation that no client sends.
     *
     * @return array{services: int, requests: int, methods: int, types: int, enums: int, refusals: int, untypedFields: int, droppedParameters: int}
     */
    public function counts(): array
    {
        $untyped = 0;
        foreach ($this->types as $type) {
            foreach ($type->fields as $field) {
                $untyped += $field->type->holds(TypeKind::Json) ? 1 : 0;
            }
        }

        $requests = $this->requests();

        return [
            'services' => count($this->services),
            'requests' => count($requests),
            'methods' => count($this->methods()),
            'types' => count($this->types),
            'enums' => count($this->enums),
            'refusals' => count($this->refusals),
            'untypedFields' => $untyped,
            'droppedParameters' => array_sum(array_map(fn (Request $request): int => count($request->dropped), $requests)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'contract' => $this->contract,
            'counts' => $this->counts(),
            'services' => array_map(fn (Service $service): array => $service->toArray(), $this->services),
            'types' => array_map(fn (RecordType $type): array => $type->toArray(), $this->types),
            'enums' => array_map(fn (EnumType $enum): array => $enum->toArray(), $this->enums),
            'refusals' => $this->refusals,
        ];
    }
}
