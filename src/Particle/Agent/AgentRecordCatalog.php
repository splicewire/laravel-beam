<?php

namespace Splicewire\Beam\Particle\Agent;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use ReflectionClass;
use Schemastud\DataSchemas\Generators\JsonSchemaGenerator;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Authorization\AbilityResolver;
use Splicewire\Beam\Authorization\ResourceReadGuard;
use Splicewire\Beam\Filters\ResourceFilterDefinition;
use Splicewire\Beam\Frame\ParticleResourceActions;
use Splicewire\Beam\Particle\AgentAccess;
use Splicewire\Beam\Particle\Backing\BackingResolver;
use Splicewire\Beam\Particle\Backing\DeclaresFilterVocabulary;
use Splicewire\Beam\Particle\DetachedRequest;
use Splicewire\Beam\Particle\ParticleOperation;
use Splicewire\Beam\Particle\ParticleOperationRegistry;
use Splicewire\Beam\Particle\ParticleResource;
use Splicewire\Beam\Particle\ParticleResourceRegistry;
use Splicewire\Beam\Particle\Subject\ActorSubject;
use Splicewire\Beam\Particle\Subject\NoSubject;

/**
 * What the generic record tools tell a model about the records it may work with (ai-maturity-angle 01 Ruling 5,
 * ticket 09). It is transport-free: beam-mcp's `list_record_types` and `describe_record_type` are thin shells over
 * it, and nothing here reads a request, a session or an ambient user. The actor is always passed in.
 *
 * It describes; it never reads a row. Every answer is built from declarations: the resource's read Data, its filter
 * vocabulary and includes, and its ops' summaries and input Data.
 *
 * **What is offered.** A resource is listed when it declares `agent: AgentAccess::Read|Write`, or when it carries
 * at least one `agent: true` op the actor may run. An op is listed only when it declares `agent: true`; one without
 * the opt-in is never listed, whatever its resource says.
 *
 * **Who may see it.** The resource's declared read ability is asked for the actor, and a guest needs a declared
 * Public Read, through {@see ResourceReadGuard} with a {@see DetachedRequest} so no ambient route is read. An op is
 * asked through the cross-transport {@see AbilityResolver} with the op's own effective ability on every plane
 * decidable without a record: none (`abilityModel: false` or `NoSubject`), a cross-model class, or the actor itself.
 * An op whose subject is a record is listed, and the record's check happens when it is called (Ruling 3, F5).
 */
class AgentRecordCatalog
{
    /** The most entries one listing returns (Ruling 5). */
    public const LIMIT = 50;

    public function __construct(
        protected ParticleResourceRegistry $resources,
        protected ParticleOperationRegistry $operations,
        protected AbilityResolver $abilities,
        protected ResourceReadGuard $readGuard,
    ) {}

    /**
     * Up to {@see LIMIT} record types the actor may work with, filtered by a case-insensitive substring of their
     * type or label.
     *
     * @return list<array{type: string, label: string, access: 'read'|'write'|'none', actions: list<array{name: string, summary: string, kind: string}>}>
     */
    public function list(?Authenticatable $actor, ?string $query = null): array
    {
        $needle = Str::lower(trim((string) $query));
        $listed = [];

        foreach ($this->resources->all() as $resource) {
            $entry = $this->entry($resource, $actor);

            if ($entry === null) {
                continue;
            }
            if ($needle !== '' && ! Str::contains(Str::lower($entry['type'].' '.$entry['label']), $needle)) {
                continue;
            }

            $listed[] = $entry;

            if (count($listed) === self::LIMIT) {
                break;
            }
        }

        return $listed;
    }

    /**
     * One record type in full, or one of its actions when `$action` is named. Null when the type, or the action, is
     * not offered to this actor, so an unknown name and an unoffered one read the same.
     *
     * @return array<string, mixed>|null
     */
    public function describe(?Authenticatable $actor, string $type, ?string $action = null): ?array
    {
        $resource = $this->resources->find($type);
        $entry = $resource === null ? null : $this->entry($resource, $actor);

        if ($resource === null || $entry === null) {
            return null;
        }

        if ($action !== null) {
            $operation = $this->visibleOperation($resource, $action, $actor);

            return $operation === null ? null : $this->describeAction($resource, $operation);
        }

        $reads = $this->access($resource) !== null;

        return [
            'type' => $entry['type'],
            'label' => $entry['label'],
            'access' => $entry['access'],
            'fields' => $reads ? $this->schemaOf($resource->data) : null,
            'filters' => $reads ? $this->filters($resource) : null,
            'includes' => $reads ? array_map('strval', array_keys($this->includeMap($resource->includes))) : [],
            'writable' => $this->access($resource) === AgentAccess::Write && ! $resource->readOnly,
            'actions' => $entry['actions'],
        ];
    }

    /** @return array{type: string, label: string, access: 'read'|'write'|'none', actions: list<array{name: string, summary: string, kind: string}>}|null */
    protected function entry(ParticleResource $resource, ?Authenticatable $actor): ?array
    {
        $access = $this->access($resource);
        $actions = array_map(fn (ParticleOperation $op): array => [
            'name' => $op->name,
            'summary' => (string) $op->summary,
            'kind' => $op->kind->value,
        ], $this->visibleOperations($resource, $actor));

        if ($access === null && $actions === []) {
            return null;
        }
        if (! $this->readable($resource, $actor)) {
            return null;
        }

        return [
            'type' => $resource->key,
            'label' => $resource->label !== '' ? $resource->label : Str::headline($resource->key),
            'access' => $access === null ? 'none' : $access->value,
            'actions' => $actions,
        ];
    }

    /** The access a resource declares for agents; null when it offers none (`false` or undeclared). */
    protected function access(ParticleResource $resource): ?AgentAccess
    {
        return $resource->agent instanceof AgentAccess ? $resource->agent : null;
    }

    /** The resource's own read boundary for this actor, asked without any ambient request. */
    protected function readable(ParticleResource $resource, ?Authenticatable $actor): bool
    {
        $request = DetachedRequest::for([], $actor);

        return $this->readGuard->inspectGuestReadFor($resource, $actor)->allowed()
            && $this->readGuard->inspectDeclaredAbilityFor($resource, $actor, $request)->allowed();
    }

    /** @return list<ParticleOperation> */
    protected function visibleOperations(ParticleResource $resource, ?Authenticatable $actor): array
    {
        $visible = array_filter(
            $this->operations->forResource($resource->key),
            fn (ParticleOperation $op): bool => $op->offeredToAgents() && $this->mayRun($op, $actor),
        );

        usort($visible, fn (ParticleOperation $a, ParticleOperation $b): int => strcmp($a->name, $b->name));

        return $visible;
    }

    protected function visibleOperation(ParticleResource $resource, string $name, ?Authenticatable $actor): ?ParticleOperation
    {
        foreach ($this->visibleOperations($resource, $actor) as $operation) {
            if ($operation->name === $name) {
                return $operation;
            }
        }

        return null;
    }

    /**
     * Whether the listing may offer this op to the actor. The ability is the op's own effective ability (no mount
     * realm on this transport), asked of the shared resolver on the plane the op declares. A record plane cannot be
     * decided without the record, so it is offered and the call decides.
     */
    protected function mayRun(ParticleOperation $operation, ?Authenticatable $actor): bool
    {
        if (! is_string($operation->ability)) {
            return false;
        }

        $resolver = $operation->subjectResolverClass();

        $subject = match (true) {
            $operation->abilityModel === false => null,
            is_string($operation->abilityModel) => $operation->abilityModel,
            $resolver === NoSubject::class => null,
            $resolver === ActorSubject::class => $actor,
            default => false,
        };

        if ($subject === false) {
            return true;
        }

        // A string ability in is a string ability out: effectiveAbility() only swaps a string for a mapped string.
        /** @var string $ability */
        $ability = app(ParticleResourceActions::class)->effectiveAbility($operation, null, null);

        return $this->abilities->allows($actor, $ability, $subject, $ability !== $operation->ability);
    }

    /** @return array<string, mixed> */
    protected function describeAction(ParticleResource $resource, ParticleOperation $operation): array
    {
        $input = $operation->input;

        return [
            'type' => $resource->key,
            'name' => $operation->name,
            'summary' => (string) $operation->summary,
            'description' => $operation->description,
            'kind' => $operation->kind->value,
            'subject' => match ($operation->subjectResolverClass()) {
                ActorSubject::class => 'actor',
                NoSubject::class => 'none',
                default => 'record',
            },
            'input' => is_string($input) ? $this->schemaOf($input) : null,
            'errors' => array_map(
                fn (string $data): array => $this->schemaOf($data) ?? [],
                $operation->declaredErrors() ?? [],
            ),
        ];
    }

    /**
     * The read fields' filter vocabulary: the backing's own when it declares one, else the resource's registered
     * filter query, else empty. The same order `ResourceFilters::schema()` serves, without its request-bound guard.
     *
     * @return array<string, mixed>
     */
    protected function filters(ParticleResource $resource): array
    {
        if ((new BackingResolver)->hasCapability($resource->backing, DeclaresFilterVocabulary::class)) {
            $backing = $resource->backing();

            if ($backing instanceof DeclaresFilterVocabulary) {
                return $backing->filterVocabulary()->toSchema();
            }
        }

        $definition = app(ResourceFilterDefinition::class)->definition($resource->key);

        if ($definition !== null) {
            return $this->schemaOf($definition->data) ?? ['type' => 'object', 'properties' => (object) []];
        }

        return ['type' => 'object', 'properties' => (object) []];
    }

    /** @return array<string, mixed>|null the JSON Schema of a Data class, or null for anything else */
    protected function schemaOf(?string $data): ?array
    {
        if ($data === null || ! is_subclass_of($data, Data::class)) {
            return null;
        }

        return (new JsonSchemaGenerator(['strategies' => config('data-schemas.strategies')]))->generate(new ReflectionClass($data));
    }

    /**
     * `includes:` is a list of names or a name ⇒ constraint map; either way the names are the keys an agent asks for.
     *
     * @param  array<array-key, mixed>  $includes
     * @return array<string, mixed>
     */
    protected function includeMap(array $includes): array
    {
        $map = [];

        foreach ($includes as $key => $value) {
            is_int($key) ? $map[(string) $value] = true : $map[$key] = $value;
        }

        return $map;
    }
}
