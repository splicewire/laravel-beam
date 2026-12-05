<?php

namespace Splicewire\Beam\Filters\Data;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Rushing\DataFilters\SavedFilters\SavedFilter;
use Schemastud\DataSchemas\Attributes\MapValues;
use Schemastud\Frame\Authorization\ResourceAuthorizer;
use Schemastud\Frame\Contracts\ResourceRegistry;
use Schemastud\Frame\Data\ResourceCapabilitiesData;
use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Attributes\WithTransformer;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;
use Splicewire\Beam\Data\BeamData;
use Splicewire\Beam\Filters\SavedFilterResourceHandler;
use Splicewire\Beam\Filters\SavedFilterService;
use Splicewire\Beam\Particle\Attributes\ParticleResource;

/**
 * Contextual CRUD resource. Its label frames it, so it stays in the Frame manifest, whose `contexts` carry the
 * `can.create` that facets' Save View reads. `section: null` keeps it out of every navigation tree (ticket 17,
 * DECISION Q1: a label with explicit no-nav placement, never a switch).
 */
#[ParticleResource(
    key: 'saved-filters',
    label: 'Saved filters',
    section: null,
    backing: SavedFilter::class,
    data: SavedFilterData::class,
    input: SavedFilterInputData::class,
    editData: SavedFilterEditData::class,
    handler: SavedFilterResourceHandler::class,
)]
#[TypeScript]
class SavedFilterData extends BeamData
{
    /** @param Builder<SavedFilter> $query
     * @return Builder<SavedFilter>
     */
    public static function scope(Builder $query): Builder
    {
        return app(SavedFilterService::class)->scopeToVisibleRows($query, Auth::user());
    }

    /** @param array<string, mixed> $queryParameters */
    public function __construct(
        public string $id,
        public string $name,
        public string $resource,
        #[MapName('queryParameters'), MapValues]
        #[WithTransformer(QueryParametersTransformer::class)]
        public array $queryParameters,
        public string $visibility,
        #[MapName('isDefault')]
        public bool $isDefault,
        public ResourceCapabilitiesData $can,
    ) {}

    public static function fromSavedFilter(SavedFilter $saved): self
    {
        return new self($saved->id, $saved->name, $saved->resource, $saved->query_parameters ?? [], $saved->visibility->value, $saved->is_default, self::capabilities($saved));
    }

    private static function capabilities(SavedFilter $saved): ResourceCapabilitiesData
    {
        $definition = app(ResourceRegistry::class)->get('saved-filters');

        $capabilities = app(ResourceAuthorizer::class)->recordCapabilities($definition, $saved);
        if (! app(SavedFilterService::class)->allowsMutation($saved)) {
            $capabilities['update'] = false;
            $capabilities['delete'] = false;
        }

        return ResourceCapabilitiesData::from($capabilities);
    }
}
