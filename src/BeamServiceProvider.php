<?php

namespace Splicewire\Beam;

use Closure;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Events\LocaleUpdated;
use Illuminate\Foundation\Http\Kernel as FoundationHttpKernel;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Number;
use Rushing\DataFilters\Contracts\ResourceModelResolver;
use Rushing\DataFilters\DataFilterManager;
use Rushing\DataFilters\Registry\ResourceDefinition as FilterResourceDefinition;
use Rushing\DataFilters\Registry\ResourceRegistry as FilterResourceRegistry;
use Rushing\DataFilters\SavedFilters\SavedFilter;
use Rushing\Doctor\DoctorAudit;
use Rushing\PermissionCascade\Authorization\CredentialScopeGate;
use Rushing\PermissionCascade\Authorization\CredentialScopeRefusal;
use Rushing\PermissionCascade\Authorization\DecisionNames;
use Rushing\PermissionCascade\Contracts\EntitlementResolver;
use Rushing\PermissionCascade\Support\CascadePolicyRegistrar;
use Rushing\Popcorn\Concerns\ChainsTraitMethods;
use Rushing\Popcorn\Contracts\ChainsTraitMethods as ChainsTraitMethodsContract;
use Rushing\Popcorn\Registries\Key;
use Rushing\Popcorn\Registries\Registrant;
use Rushing\Popcorn\Registries\Registrars\AttributeRegistrar;
use Rushing\Popcorn\Registries\RegistryIndex;
use Rushing\Popcorn\Registries\ScopesRegistrant;
use Rushing\Surgeon\Audit\PackageGraph;
use Rushing\Surgeon\Operation\CallbackConformanceManifest;
use Rushing\Surgeon\Operation\ConformanceManifest;
use Rushing\Surgeon\Operation\Operation;
use Rushing\Surgeon\Operation\SuggestsOperations;
use Rushing\Versioning\Contracts\RecordReconciler;
use Schemastud\DataSchemas\Contracts\SchemaRegistry;
use Schemastud\DataSchemas\Contracts\SchemaText;
use Schemastud\DataSchemas\Generators\Generator;
use Schemastud\DataSchemas\Lifecycle\FilesystemSchemaRegistry;
use Schemastud\DataSchemas\Migration\AcceptanceGate;
use Schemastud\Frame\Authorization\DenyingResourceActionAuthorizer;
use Schemastud\Frame\Authorization\OpenResourceAccessGate;
use Schemastud\Frame\Authorization\ResourceAuthorizer;
use Schemastud\Frame\Contracts\FrameResourceHandlerResolver;
use Schemastud\Frame\Contracts\ResourceAccessGate;
use Schemastud\Frame\Contracts\ResourceActionAuthorizer;
use Schemastud\Frame\Contracts\ResourceContextContributor;
use Schemastud\Frame\Contracts\ResourceSchemaResolver;
use Schemastud\Frame\Contracts\WidgetLabel;
use Schemastud\Frame\Contracts\WriteSubjectResolver;
use Schemastud\Frame\Realm\RealmDefinition;
use Schemastud\Frame\Registry\CompositeResourceRegistry;
use Schemastud\Frame\Registry\ContextContributorRegistry;
use Schemastud\Frame\Registry\WidgetContextProjector;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Splicewire\Beam\Agreements\Http\EnforceRouteRequirements;
use Splicewire\Beam\Agreements\Http\RequireAgreement;
use Splicewire\Beam\Agreements\RouteRequirementIndex;
use Splicewire\Beam\Authorization\AbilityResolver;
use Splicewire\Beam\Authorization\AccessError;
use Splicewire\Beam\Authorization\ActorPort;
use Splicewire\Beam\Authorization\BeamSchemaPolicy;
use Splicewire\Beam\Authorization\GitRepoPolicy;
use Splicewire\Beam\Authorization\GuardActorAdapter;
use Splicewire\Beam\Authorization\SeatGate;
use Splicewire\Beam\Brand\BrandResolver;
use Splicewire\Beam\Brand\ConfigBrandResolver;
use Splicewire\Beam\Capabilities\CapabilityRegistry;
use Splicewire\Beam\Collections\CollectionFormSchema;
use Splicewire\Beam\Collections\CollectionResolutionScope;
use Splicewire\Beam\Collections\CollectionResourceContextNodes;
use Splicewire\Beam\Collections\CollectionSchemaResolver;
use Splicewire\Beam\Concerns\BootsBeamRouteNamespace;
use Splicewire\Beam\Config\ConfigSectionAccess;
use Splicewire\Beam\Config\ConfigSectionRegistry;
use Splicewire\Beam\Config\Overrides\ConfigOverlay;
use Splicewire\Beam\Config\Overrides\ConfigOverrideCounter;
use Splicewire\Beam\Config\Overrides\ConfigOverrideScope;
use Splicewire\Beam\Config\Overrides\ConfigOverrideStore;
use Splicewire\Beam\Config\Overrides\ConfigTenantOverlay;
use Splicewire\Beam\Config\Sections\BeamBrandSection;
use Splicewire\Beam\Config\Sections\BeamClientSection;
use Splicewire\Beam\Config\Sections\BeamCoreSection;
use Splicewire\Beam\Config\Sections\BeamSeedSection;
use Splicewire\Beam\Config\Sections\WebhooksSection;
use Splicewire\Beam\Console\BeamDoctorCommand;
use Splicewire\Beam\Console\BeamInstallCommand;
use Splicewire\Beam\Console\BeamSeedCommand;
use Splicewire\Beam\Console\BrowserCoverageCommand;
use Splicewire\Beam\Console\ConfigSectionSchemasCommand;
use Splicewire\Beam\Console\ConvergencePreflightCommand;
use Splicewire\Beam\Console\DocblockCommand;
use Splicewire\Beam\Console\EnvPrefixBaselineCommand;
use Splicewire\Beam\Console\FrameCacheCommand;
use Splicewire\Beam\Console\FrameClearCommand;
use Splicewire\Beam\Console\GenerateAssetsCommand;
use Splicewire\Beam\Console\GenerateClientSdkCommand;
use Splicewire\Beam\Console\GenerateContributedTypesCommand;
use Splicewire\Beam\Console\HouseStyleCommand;
use Splicewire\Beam\Console\LangKeysCommand;
use Splicewire\Beam\Console\LangMissingCommand;
use Splicewire\Beam\Console\LangRatchetCommand;
use Splicewire\Beam\Console\LangRungsCommand;
use Splicewire\Beam\Console\MakeConfigSectionCommand;
use Splicewire\Beam\Console\MakePageCommand;
use Splicewire\Beam\Console\MakeParticleBackingCommand;
use Splicewire\Beam\Console\MakeParticleOpCommand;
use Splicewire\Beam\Console\MakeParticleRelativeCommand;
use Splicewire\Beam\Console\MakeParticleResourceCommand;
use Splicewire\Beam\Console\MakeWorkflowCommand;
use Splicewire\Beam\Console\ParticleResourcesCommand;
use Splicewire\Beam\Console\RecordBrowserBaselinesCommand;
use Splicewire\Beam\Console\RegistryConformanceCommand;
use Splicewire\Beam\Console\UndeclaredSurfaceCommand;
use Splicewire\Beam\Console\VerifyDeclaredTypesCommand;
use Splicewire\Beam\Data\HookData;
use Splicewire\Beam\Discovery\ResourceDiscoveryAutoMounter;
use Splicewire\Beam\Discovery\ResourceMountMap;
use Splicewire\Beam\Discovery\RouteReachability;
use Splicewire\Beam\Doctor\AgentsMdConventionAudit;
use Splicewire\Beam\Doctor\BeamDoctorManifest;
use Splicewire\Beam\Doctor\BootReadConfigAudit;
use Splicewire\Beam\Doctor\BrowserSuiteMountAudit;
use Splicewire\Beam\Doctor\ConfigFacadeReferenceAudit;
use Splicewire\Beam\Doctor\ConfigSectionCoverageAudit;
use Splicewire\Beam\Doctor\ConfigStoredListRowAudit;
use Splicewire\Beam\Doctor\DeadConfigKeyAudit;
use Splicewire\Beam\Doctor\EnvPrefixAudit;
use Splicewire\Beam\Doctor\FamilySourceCoverageAudit;
use Splicewire\Beam\Doctor\FamilyTokenContractAudit;
use Splicewire\Beam\Doctor\FlowDoctorAudit;
use Splicewire\Beam\Doctor\FramedDeclarationAudit;
use Splicewire\Beam\Doctor\FrameWireKeysAudit;
use Splicewire\Beam\Doctor\GlobalReadBoundaryAudit;
use Splicewire\Beam\Doctor\GuestReadablePublicReadAudit;
use Splicewire\Beam\Doctor\IdentifierLabelAudit;
use Splicewire\Beam\Doctor\KeyTypeConformanceAudit;
use Splicewire\Beam\Doctor\LedgerAheadOfRepositoryAudit;
use Splicewire\Beam\Doctor\LocalizationCoverageAudit;
use Splicewire\Beam\Doctor\LocalizationDeclarationAudit;
use Splicewire\Beam\Doctor\LocalizationEnglishDerivationAudit;
use Splicewire\Beam\Doctor\LocalizationLangFileAudit;
use Splicewire\Beam\Doctor\LocalizationUnresolvedLiteralKeyAudit;
use Splicewire\Beam\Doctor\MarketingSampleAudit;
use Splicewire\Beam\Doctor\MigrationOrderingAudit;
use Splicewire\Beam\Doctor\OpenListResourceAudit;
use Splicewire\Beam\Doctor\OrphanedGroupWordAudit;
use Splicewire\Beam\Doctor\PackageStubConflictAudit;
use Splicewire\Beam\Doctor\ParticleCapabilityDisagreementAudit;
use Splicewire\Beam\Doctor\ParticleIdConstraintKeyTypeAudit;
use Splicewire\Beam\Doctor\RegistryConformanceAudit;
use Splicewire\Beam\Doctor\RequirementRefusalDeclaredAudit;
use Splicewire\Beam\Doctor\RetiredMigrationAudit;
use Splicewire\Beam\Doctor\ScopedReadAuthenticationAudit;
use Splicewire\Beam\Doctor\StubStaticReferenceAudit;
use Splicewire\Beam\Doctor\Support\FacadeConformanceScope;
use Splicewire\Beam\Doctor\Support\FamilyTailwindScan;
use Splicewire\Beam\Doctor\Support\TrackerTicketStatus;
use Splicewire\Beam\Doctor\TestRunnerConformanceAudit;
use Splicewire\Beam\Doctor\UndeclaredAffordanceAudit;
use Splicewire\Beam\Doctor\UndeclaredAgentOfferAudit;
use Splicewire\Beam\Doctor\UndeclaredInputAudit;
use Splicewire\Beam\Doctor\UndeclaredOperationSummaryAudit;
use Splicewire\Beam\Doctor\UndeclaredOutputAudit;
use Splicewire\Beam\Doctor\UndeclaredRegistryShapeAudit;
use Splicewire\Beam\Doctor\UndefinedEntitlementKeyAudit;
use Splicewire\Beam\Doctor\UngatedOperationAudit;
use Splicewire\Beam\Doctor\UngatedResourceReadAudit;
use Splicewire\Beam\Doctor\UngatedWriteAudit;
use Splicewire\Beam\Doctor\UngatedWriteOperationAudit;
use Splicewire\Beam\Doctor\UnguardedCreateAudit;
use Splicewire\Beam\Doctor\UnnamedRequirementRouteAudit;
use Splicewire\Beam\Doctor\UnrehearsableStubAudit;
use Splicewire\Beam\Doctor\UnseamedRequirementSlotAudit;
use Splicewire\Beam\Doctor\UnverifiedOnPopulatedTableAudit;
use Splicewire\Beam\Entitlements\EntitlementGate;
use Splicewire\Beam\Entitlements\EntitlementKeyUniverse;
use Splicewire\Beam\Events\BeamEventRegistrar;
use Splicewire\Beam\Events\EventTypeRegistry;
use Splicewire\Beam\Events\HookEventRegistrar;
use Splicewire\Beam\Events\ParticlePersistedEventRegistrar;
use Splicewire\Beam\Events\ResourceKeyOracle;
use Splicewire\Beam\Facades\Beam;
use Splicewire\Beam\Filters\Data\SavedFilterData;
use Splicewire\Beam\Filters\SavedFilterPolicy;
use Splicewire\Beam\Flows\FlowCatalog;
use Splicewire\Beam\Frame\DefaultParticleResourceHandlerResolver;
use Splicewire\Beam\Frame\FrameResourceManifest;
use Splicewire\Beam\Frame\ParticleActionAuthorizer;
use Splicewire\Beam\Frame\ParticleResourceActions;
use Splicewire\Beam\Frame\ParticleResourceRegistryAdapter;
use Splicewire\Beam\Http\ArrayResponseEnvelope;
use Splicewire\Beam\Http\ConfiguredResponseEnvelope;
use Splicewire\Beam\Http\Contracts\ResponseEnvelope;
use Splicewire\Beam\Http\Middleware\ApplyConfigOverrides;
use Splicewire\Beam\Http\Middleware\HoneypotMiddleware;
use Splicewire\Beam\Http\Particle\ParticleController;
use Splicewire\Beam\Http\Particle\ParticleOperationController;
use Splicewire\Beam\Http\PublicIntakeController;
use Splicewire\Beam\Install\BeamInstallManifest;
use Splicewire\Beam\Install\ComposerVendorDirectory;
use Splicewire\Beam\Install\MigrationFiles;
use Splicewire\Beam\Localization\BeamSchemaText;
use Splicewire\Beam\Localization\BeamTranslator;
use Splicewire\Beam\Localization\BeamWidgetLabel;
use Splicewire\Beam\Localization\Catalog\KeyCatalog;
use Splicewire\Beam\Localization\Catalog\LangFileLines;
use Splicewire\Beam\Localization\Config\LocalizationSection;
use Splicewire\Beam\Localization\Contracts\BrandLocaleSource;
use Splicewire\Beam\Localization\Contracts\PersonLocaleSource;
use Splicewire\Beam\Localization\Contracts\TenantLocaleSource;
use Splicewire\Beam\Localization\DeclaredText;
use Splicewire\Beam\Localization\FrameText;
use Splicewire\Beam\Localization\Http\ResolveLocale;
use Splicewire\Beam\Localization\LocaleResolver;
use Splicewire\Beam\Localization\LocaleScope;
use Splicewire\Beam\Localization\LocalizationContext;
use Splicewire\Beam\Localization\MissingTranslationKey;
use Splicewire\Beam\Localization\Sources\ConfigBrandLocaleSource;
use Splicewire\Beam\Localization\Sources\NullLocaleSource;
use Splicewire\Beam\Localization\TextNamespaces;
use Splicewire\Beam\Localization\TranslatedPropertyTextStrategy;
use Splicewire\Beam\Models\BeamParticle;
use Splicewire\Beam\Models\BeamSchema;
use Splicewire\Beam\Models\BeamSubmission;
use Splicewire\Beam\Models\CentralActivityLog;
use Splicewire\Beam\Models\GitRepo;
use Splicewire\Beam\Models\Hook;
use Splicewire\Beam\Nav\NavSectionRegistry;
use Splicewire\Beam\Ownership\Contracts\OwnershipEdgeStore;
use Splicewire\Beam\Ownership\EloquentOwnershipEdgeStore;
use Splicewire\Beam\Ownership\OwnershipGraph;
use Splicewire\Beam\Particle\Attributes\AttributedParticleDiscovery;
use Splicewire\Beam\Particle\Attributes\ParticleOp;
use Splicewire\Beam\Particle\Attributes\ParticleResource as ParticleResourceAttribute;
use Splicewire\Beam\Particle\Backing\Merge\MergeStrategyRegistry;
use Splicewire\Beam\Particle\Contribution\ContributionContextNodes;
use Splicewire\Beam\Particle\Contribution\ResourceContributionRegistry;
use Splicewire\Beam\Particle\DeadResolvingHookGuard;
use Splicewire\Beam\Particle\Mount\ParticleMounter;
use Splicewire\Beam\Particle\Mount\ParticleMountManager;
use Splicewire\Beam\Particle\ParticleOperationRegistry;
use Splicewire\Beam\Particle\ParticleRelativeRegistry;
use Splicewire\Beam\Particle\ParticleResource;
use Splicewire\Beam\Particle\ParticleResourceModelResolver;
use Splicewire\Beam\Particle\ParticleResourceRegistry;
use Splicewire\Beam\Particle\ParticleWriteSubjectResolver;
use Splicewire\Beam\Particle\Registry\RealmResourceSurfaceLocator;
use Splicewire\Beam\Particle\Registry\ResourceRegistryBacking;
use Splicewire\Beam\Particle\Registry\ResourceSurfaceLocator;
use Splicewire\Beam\Particle\ResourceRegistryReport;
use Splicewire\Beam\Query\HookResourceQuery;
use Splicewire\Beam\Read\Contracts\ParticleHydrator;
use Splicewire\Beam\Read\PayloadParticleReader;
use Splicewire\Beam\Realm\CentralTenancyContext;
use Splicewire\Beam\Realm\ConfigTenantResolver;
use Splicewire\Beam\Realm\Contracts\TenancyContext;
use Splicewire\Beam\Realm\Contracts\TenantResolver;
use Splicewire\Beam\Realm\RealmEntitlementResourceGate;
use Splicewire\Beam\Realm\RealmOverlayRegistry;
use Splicewire\Beam\Realm\RealmRegistry;
use Splicewire\Beam\Realm\RealmResourceOverride;
use Splicewire\Beam\Realm\RealmResourceRegistry;
use Splicewire\Beam\Routing\RouteActionMetadataReader;
use Splicewire\Beam\Routing\RouteMetadataReader;
use Splicewire\Beam\Schema\Contracts\SchemaTargetResolver;
use Splicewire\Beam\Schema\IdentifierLabels;
use Splicewire\Beam\Schema\RegistrySchemaTargetResolver;
use Splicewire\Beam\Schema\SchemaLadderMigrator;
use Splicewire\Beam\Schema\SchemaRegistryRevision;
use Splicewire\Beam\Schema\SchemaSources;
use Splicewire\Beam\Seed\BeamSeedManifest;
use Splicewire\Beam\Seed\SeedingScenario;
use Splicewire\Beam\Seed\SeedingScenarioRegistry;
use Splicewire\Beam\Seed\SeedStep;
use Splicewire\Beam\Source\Contracts\ForeignSourceProjector;
use Splicewire\Beam\Source\LadderForeignSourceProjector;
use Splicewire\Beam\Source\ParticleRouteManifestSource;
use Splicewire\Beam\Source\ParticleShadower;
use Splicewire\Beam\Source\RouteManifestSourceRegistry;
use Splicewire\Beam\Storage\GitRepoRegistrar;
use Splicewire\Beam\Surface\GroupRegistry;
use Splicewire\Beam\Surface\RuntimeCorroborator;
use Splicewire\Beam\Surgeon\AuditScanPaths;
use Splicewire\Beam\Surgeon\BareParticleMountAudit;
use Splicewire\Beam\Surgeon\CentralPinJustificationAudit;
use Splicewire\Beam\Surgeon\CentralPinRelationIdentityAudit;
use Splicewire\Beam\Surgeon\CentralPinResolvabilityAudit;
use Splicewire\Beam\Surgeon\ClientRuntimeContractAudit;
use Splicewire\Beam\Surgeon\ClosedVocabularyAudit;
use Splicewire\Beam\Surgeon\ComposedTableConfigAudit;
use Splicewire\Beam\Surgeon\DeclarationDocblockAudit;
use Splicewire\Beam\Surgeon\DocblockTierAudit;
use Splicewire\Beam\Surgeon\DuplicateRouteNameAudit;
use Splicewire\Beam\Surgeon\EnvelopeCopyAudit;
use Splicewire\Beam\Surgeon\HouseStyleAudit;
use Splicewire\Beam\Surgeon\InertiaPropShapeAudit;
use Splicewire\Beam\Surgeon\InstallDesiredStateAudit;
use Splicewire\Beam\Surgeon\ListedResourceDisplacementAudit;
use Splicewire\Beam\Surgeon\MacroDeclaredSurfaceAudit;
use Splicewire\Beam\Surgeon\ModelSurfaceCoverageAudit;
use Splicewire\Beam\Surgeon\MorphAliasCoverageAudit;
use Splicewire\Beam\Surgeon\MorphTokenBypassAudit;
use Splicewire\Beam\Surgeon\ParticleControllerRedundancyAudit;
use Splicewire\Beam\Surgeon\ParticleOperationBypassAudit;
use Splicewire\Beam\Surgeon\ParticleWriteBypassAudit;
use Splicewire\Beam\Surgeon\RealmGateCoverageAudit;
use Splicewire\Beam\Surgeon\ResponseEnvelopeAudit;
use Splicewire\Beam\Surgeon\SchemaProjectionDriftAudit;
use Splicewire\Beam\Surgeon\SdkEndpointDriftAudit;
use Splicewire\Beam\Surgeon\SdkHookMigrationAudit;
use Splicewire\Beam\Surgeon\SdkHookMigrationBridge;
use Splicewire\Beam\Surgeon\SdkReturnsCoverageAudit;
use Splicewire\Beam\Surgeon\SdkReturnsHandlerAgreementAudit;
use Splicewire\Beam\Surgeon\SdkReturnsTypeScriptResolutionAudit;
use Splicewire\Beam\Surgeon\StatusChannelLiteralDriftAudit;
use Splicewire\Beam\Surgeon\SupersededDeclarationAudit;
use Splicewire\Beam\Surgeon\Support\PackageOrigin;
use Splicewire\Beam\Surgeon\TablePrefixBypassAudit;
use Splicewire\Beam\Surgeon\TypeScriptShortNameCollisionAudit;
use Splicewire\Beam\Surgeon\TypeScriptUnknownResolutionAudit;
use Splicewire\Beam\Surgeon\UndeclaredSurfaceAudit;
use Splicewire\Beam\Surgeon\UndeclaredWriteMapAudit;
use Splicewire\Beam\Surgeon\UndescribedRegistryAudit;
use Splicewire\Beam\Surgeon\UnindexedRegistryAudit;
use Splicewire\Beam\Surgeon\UnrealmedResourceAudit;
use Splicewire\Beam\Surgeon\UnseatedNavSectionAudit;
use Splicewire\Beam\Surgeon\WireNameDeclarationAudit;
use Splicewire\Beam\Webhooks\HookSubjectPruner;
use Splicewire\Beam\Write\Contracts\WriteGate;
use Splicewire\Beam\Write\GateWriteGate;
use Splicewire\Beam\Write\ParticleWriter;

/**
 * The beam-core provider. beam is the schema-driven-CMS core: it composes the open schema
 * foundation (schemastud/laravel-data-schemas) and the open versioning foundation
 * (rushing/laravel-versioning) — depending DOWN on both (ADR-0092's allowed direction;
 * frame → beam → data-schemas is a diamond, not a cycle) — so that a schema-typed,
 * snapshot-versioned, migrate-on-read BeamParticle is what you get out of the box. It still
 * boots headless (frame, the editor rung, depends on beam, never the reverse — ADR-0082) and
 * publishes a config file plus the substrate migrations.
 *
 * The generic model traits (BeamParticle / PersistsBeamParticle, the revision trait) and the
 * host-hook registries land here via the leaf-extraction tickets; this provider is their
 * boot destination. The schema-migration adapter (SchemaLadderMigrator) + the SchemaId grammar
 * live under Splicewire\Beam\Schema; the host binds its own SchemaTargetResolver policy behind the
 * beam port.
 *
 * The substrate migrations (beam_particles, beam_versions, beam_ownership_edges, beam_submissions)
 * ship as PUBLISH-ONLY spatie/laravel-package-tools stubs — the idiomatic pattern for a
 * PackageServiceProvider. `runsMigrations` stays FALSE, so beam-core never loads them at runtime;
 * `vendor:publish --tag=beam-migrations` (or `splicewire:beam:install`) re-stamps + sequences
 * timestamped copies into the HOST at install time, which runs them. Each table is ubiquitous
 * (central + every tenant — the estate's "everything is shared by default" convention), so it
 * publishes to the SINGLE `database/migrations/shared/` destination — one file, not duplicated DDL —
 * registered via `->hasMigrations([...])` in {@see self::configurePackage()}. beam-tenancy's
 * `registerSharedMigrationsPath()` is the HOST-side half: it runs that one directory in BOTH the
 * central `migrate` pass and Stancl's tenant pass.
 *
 * Registered via `->hasMigrations([...])`, NOT `->discoversMigrations()` — its `->files()` is
 * non-recursive and would miss the `shared/` subdir. The `.stub` extension keeps the framework
 * migrator from ever loading them in place; publish re-stamps each stub to the install moment via
 * package-tools' `generateMigrationName` (auto-timestamp + sequence) — the estate-wide publish-only
 * stub pattern every beam package follows.
 *
 * Layering law (ADR-0156 inverted ADR-0082): beam -> frame, never frame -> beam. Beam is the paid
 * CMS engine and MAY reference the agnostic `Schemastud\Frame\*` foundation directly (it owns the
 * resource DECLARATION — `#[ParticleResource]` + the registry — and feeds frame's generic manifest
 * machinery through frame's ResourceRegistry port). Frame must never reference `Splicewire\Beam\*`.
 */
class BeamServiceProvider extends PackageServiceProvider implements ChainsTraitMethodsContract
{
    use BootsBeamRouteNamespace;
    use ChainsTraitMethods;
    use ScopesRegistrant;

    /** Every registry write in register()/boot() that names no `$by` records this package. */
    protected function registrant(): string
    {
        return 'splicewire/laravel-beam';
    }

    public function configurePackage(Package $package): void
    {
        $package
            ->name('laravel-beam')
            // Nested config namespace (beam-write-pipeline ticket 07): publishes config/beam/core.php,
            // merged + read as config('beam.core.*'). Never a flat config/beam.php — having both a
            // beam.php file and a beam/ dir is the one real Laravel footgun this move avoids.
            // `beam/core.php` → `beam.core.*`; `beam/client.php` → `beam.client.*` (the promoted client-SDK
            // codegen's config: out_dir, emit_stores, the http-client/route module specifiers, sources).
            // `beam/brand.php` → `beam.brand.*`: the family's one brand declaration, resolved by `Brand\BrandData`.
            // `webhooks` is the one deliberately FLAT config beam publishes — the outbound
            // webhook edge rehomed here from tower (api-surface-coherence 37), whose keys
            // `webhooks.outbound.{tries,backoff,timeout}` are a stated contract of that
            // ticket. The beam.php-vs-beam/ footgun the nesting rule exists for cannot be
            // caused by a file named `webhooks.php`; see config/webhooks.php's own note.
            // `beam/localization.php` → `beam.localization.*` (localization 06, ruling 03): the languages a host ships
            // and how a request's language resolves, declared as the `beam.localization` Config Section.
            // `beam/seed.php` → `beam.seed.*` (seeding-scenarios 01): the host's Seeding Scenario and its overrides.
            ->hasConfigFile(['beam/core', 'beam/client', 'beam/brand', 'beam/localization', 'beam/seed', 'webhooks'])
            // beam's base tables ship as PUBLISH-ONLY spatie/laravel-package-tools stubs — the idiomatic
            // pattern for a PackageServiceProvider. `runsMigrations` stays FALSE (the package-tools
            // default), so beam-core does NOT auto-load these at runtime — `vendor:publish
            // --tag=beam-migrations` re-stamps + sequences timestamped copies into the HOST and the host
            // runs them.
            //
            // Every table is UBIQUITOUS (central + every tenant — "everything is shared by default"),
            // so each publishes to the SINGLE `shared/…` destination, not a duplicated flat+tenant
            // pair. `hasMigrations([...])` (NOT `discoversMigrations()`, whose ->files() is
            // non-recursive and would miss the `shared/` subdir) routes the destination via
            // package-tools' generateMigrationName (dirname of the entry name). beam-tenancy's
            // registerSharedMigrationsPath() is what actually runs `database/migrations/shared/` in
            // both the central `migrate` pass and Stancl's tenant pass — beam-core just publishes here.
            ->hasMigrations([
                'shared/create_beam_particles_table',
                'shared/create_beam_versions_table',
                'shared/create_beam_submissions_table',
                'shared/create_beam_ownership_edges_table',
                'shared/create_beam_schemas_table',
                'shared/create_saved_filters_table',
                // config-sections 05: the config override store (ADR-0245 §9), central and every tenant schema.
                'shared/create_beam_config_overrides_table',
                // config-sections 07: operator locks (central data; the tenant-schema copy is inert).
                'shared/create_beam_config_locks_table',
                // spatie/laravel-activitylog's table, squashed here from the former central-only
                // `central_activity_log` + tenant-only `activity_log` pair (the same consolidation
                // tower already did for model-status' `statuses`). Homed alongside
                // {@see \Splicewire\Beam\Models\CentralActivityLog}, which core owns because its
                // subjects span beam-accounts and beam-tenancy and its consumers span tower and
                // beam-workflows. PUBLISH ORDER MATTERS: `lunarphp/core` ships a fixed-date
                // `2026_01_01_900001` copy with an incompatible BIGINT-morph shape, so the published
                // copy must carry a `0001_01_01_*` filename to win the race — see the stub's docblock.
                'shared/create_activity_log_table',
                // The GitRepo cache table (mirror-status-ui ticket 02) — promoted here from
                // laravel-beam-ux via surgeon:move (a repo-status cache is generic infra, not a
                // beam-ux-specific concept), so it ships under the same convention as every other
                // core table.
                'shared/create_beam_git_repos_table',
                // The hook subscription table (api-surface-coherence 38, decided by 12). SHARED because
                // a hook is meaningful in both passes: the operator realm subscribes to platform events
                // centrally, a tenant subscribes to its own. Same one-file-both-passes shape as every
                // other core table, not a duplicated flat+tenant DDL pair.
                'shared/create_beam_hooks_table',
                // The morph-id widening (ux-demo-convergence G3-FLAGSHIP-HOOKS-GUEST-LINKS). DECLARED
                // ORDER IS LOAD-BEARING: package-tools stamps each entry a second apart in listed
                // order, which is the only thing making the create above precede its own ALTER on a
                // host's disk. Editing the create reaches a fresh database only, and the convergent
                // guard THROWS on a present column of the wrong type rather than repairing it — so an
                // already-migrated host is reached by this file or by nothing.
                'shared/widen_beam_hook_morph_ids_to_string',
            ]);
    }

    public function packageRegistered(): void
    {
        // localization 07: the application translator is beam's ladder (locale outer, realm inner; ruling 05 §2).
        // {@see self::registerLocalization()}
        $this->registerLocalization();

        // Core pins a LITERAL connection name on {@see \Splicewire\Beam\Models\CentralActivityLog};
        // make that name resolve everywhere before anything can resolve the model.
        // {@see self::registerCentralConnectionAlias()}
        $this->registerCentralConnectionAlias();

        // tutorial-dx 03: an operation's context exists only while that operation validates its input (the controller
        // binds the instance for that window). Anywhere else, refuse to build one rather than autowire a context with no
        // subject, so a `rules(OperationContext $operation)` used outside an operation fails loudly instead of lying.
        $this->app->bind(Particle\OperationContext::class, fn () => throw new \LogicException(
            'An OperationContext exists only while a particle operation validates its input: a rules() that asks for one '
            .'is being resolved outside an operation (tutorial-dx 03).'
        ));

        // The Beam instance (beam-facade ticket 05) — the object the Splicewire\Beam\Facades\Beam facade
        // proxies to. FIRST, because this provider itself calls Beam::table(...) a few lines down and the
        // facade resolves through this binding.
        //
        // `scoped()`, not `singleton()`: the surface is lookup-only today (every accessor re-reads config
        // per call), so the two are indistinguishable right now — including in the console/queue contexts
        // beam actually runs in (`beam:install`, `beam:doctor`, `beam:seed`, codegen), which have exactly
        // one scope. It costs nothing and pre-pays for ambient state, whereas registering `singleton()` and
        // promoting later would mean touching the binding at precisely the moment the Octane/queue leak
        // would otherwise be introduced.
        $this->app->scoped(BeamManager::class, fn ($app) => new BeamManager($app));

        // The particle mount surface (api-surface-coherence ticket 49) — the object the
        // Splicewire\Beam\Facades\Particle facade proxies to, plus the single mount implementation both
        // it and the `Route::particle*()` macros drive.
        //
        // `ParticleMounter` is a `singleton` because it is behaviour plus ONE piece of state that has to
        // be shared across every mount in the app — its `bindingClaims()` ledger of the app-global route
        // bindings a relative mount registers (api-surface-coherence ticket 51 §1). The manager is
        // `scoped` on BeamManager's own reasoning, and additionally because it holds the Router — which
        // an Octane worker re-resolves per request.
        $this->app->singleton(ParticleMounter::class);
        // The brand is read through a resolver (ux-walkthrough IA-14, docs-walkthrough C-1); a host or DOCS-12 rebinds it.
        $this->app->bindIf(BrandResolver::class, ConfigBrandResolver::class);

        $this->app->scoped(ParticleMountManager::class, fn ($app) => new ParticleMountManager(
            $app['router'],
            $app->make(ParticleMounter::class),
        ));

        // Route beam's two BASE tables through the ONE table-prefix seam (beam-particle-rename T03):
        //
        //  - `beam_particles` — the BeamParticle model resolves its own table via Beam::table('particles')
        //    (its getTable() override), so nothing to bind here.
        //  - `beam_versions` — the durable version store lives in the versioning FOUNDATION, which holds
        //    no beam opinion and depends on nothing upward. beam depends DOWN on versioning, so beam is
        //    the allowed layer to repoint versioning's config table seam at its prefixed name. The
        //    foundation default stays `versions`; only a beam-composing host gets `beam_versions`.
        $this->app['config']->set('versioning.table', Beam::table('versions'));

        // The durable particle morph alias (beam-particle-rename T03). `beam_versions.versionable_type`
        // stores this token, and BeamParticle::getMorphClass() returns it — so the class rename (T07)
        // leaves existing version rows resolvable. ADDITIVE (Relation::morphMap), NEVER
        // enforceMorphMap: a beam-composing host (splicewire-app) has many models on class-string morphs,
        // and global enforcement would orphan every one of them. Additive registration is idempotent and
        // composes with whatever map the host already declared.
        //
        // `beam_schema` and `beam_submission` join it here. Both models already PINNED those tokens
        // from their own `getMorphClass()` overrides, but neither was ever registered — so the pin
        // was write-side only. That half-registration is a real gap, not a stylistic one:
        // `EloquentVersionStore` writes `versionable_type = $model->getMorphClass()` and
        // `Version::versionable()` is a `morphTo()`, so a token with no read-side entry produces a
        // row nothing can resolve back; and the reverse lookup several packages perform —
        // `array_search($class, Relation::$morphMap)` (TextEmbeddingsService, CompleteRequestLogListener,
        // ReplayNotificationStatus) — silently misses a write-side-only alias. No `*_type` column
        // stores either token today, so registering them is additive and safe; it closes the gap
        // before something does.
        // `hook` joins them (api-surface-coherence 38). It is not a nicety here: a hook carries TWO
        // polymorphic columns of its own (`subject_*`, `owner_*`), `hooks.disabled` / `hooks.verified`
        // declare `Hook::class` as their catalog subject, and `GET /hooks/events` publishes that subject
        // to every subscriber. Without an alias all three of those write and publish
        // `Splicewire\Beam\Models\Hook` — the package's internal namespace, on the wire, in a column,
        // and in a permission-token prefix (ADR-0118), which makes the class un-renameable by anything
        // short of a data migration. `splicewire:beam:doctor` reported exactly this.
        // `git_repo` joins for the same permission-token reason: `GitRepo` is cascade-policed (see
        // `packageBooted()`), and an unaliased model's token prefix is its slugged FQCN (ADR-0118).
        Relation::morphMap([
            'beam_particle' => BeamParticle::class,
            'beam_config_scope' => ConfigOverrideScope::class,
            'beam_schema' => BeamSchema::class,
            'beam_submission' => BeamSubmission::class,
            'git_repo' => GitRepo::class,
            'hook' => Hook::class,
        ]);

        // beam-core's DEFAULT schema-migration wiring (ADR-0138): so a headless beam app
        // gets a working migrate-on-read BeamParticle out of the box. A richer host (e.g.
        // splicewire-app) OVERRIDES both bindings — its app providers register after the
        // package's, so its system-vs-tenant TargetSchemaResolver + LLM-armed adapter win.

        $this->app->scoped(SchemaRegistryRevision::class);
        $this->app->scoped(CollectionResolutionScope::class);

        // The default target resolver: pure registry-latest, no host policy.
        $this->app->bind(
            SchemaTargetResolver::class,
            fn ($app) => new RegistrySchemaTargetResolver($app->make(SchemaRegistry::class)),
        );

        // The default reconciler: the schema-ladder adapter over the container's
        // data-schemas registry + generator, bound to the default target resolver. No
        // TransformRegistry and no LLM factory — a headless beam app's read path is cheap
        // rungs only (a host arms the eager drain).
        //
        // The generator is the CONTAINER'S, not a hand-built `JsonSchemaGenerator`. That construction
        // was correct on config and blind on dispatch: `data-schemas.generators` is a LIST and the rule
        // "the first member whose canGenerate() accepts this class" lives only inside `ChainedGenerator`,
        // so at a multi-generator host (~/Herd/thingsontv) this bound the WRONG member. That matters more
        // here than anywhere else in this sweep, because this feeds SchemaLadderMigrator's migrate-on-read
        // for BeamParticle — the wrong generator does not produce a missing doc, it produces a target
        // schema the record is then diffed against and MIGRATED INTO. Silently wrong persisted data.
        //
        // Resolved lazily inside the closure, so the data-schemas provider's own binding is in place by
        // the time anything makes a RecordReconciler — this is register(), and nothing is resolved here.
        // The refusal path is guarded inside the adapter (per-class, which is the only place
        // `canGenerate()` can be asked); see the long note on `SchemaLadderMigrator::targetSchema()`.
        $this->app->bind(RecordReconciler::class, fn ($app) => new SchemaLadderMigrator(
            $app->make(SchemaRegistry::class),
            $app->make(Generator::class),
            targetResolver: $app->make(SchemaTargetResolver::class),
        ));

        // The beam write pipeline (ADR-0150 / beam-write-pipeline ticket 03). The DEFAULT WriteGate
        // delegates to the Laravel authorization gate — deny-by-default, existing create/update policies
        // keep governing. A host that wants public intake binds a permissive gate + allow-list instead
        // (ticket 04). The ParticleWriter composes the gate, the shipped target resolver, the acceptance
        // gate, and the event dispatcher into the one validate → authorize → persist → emit path.
        $this->app->bind(
            WriteGate::class,
            fn ($app) => new GateWriteGate($app->make(Gate::class)),
        );

        $this->app->bind(ParticleWriter::class, fn ($app) => new ParticleWriter(
            $app->make(WriteGate::class),
            $app->make(SchemaTargetResolver::class),
            new AcceptanceGate,
            $app->make(Dispatcher::class),
        ));

        // The source projection seam (sourced-particles ticket 06): the default projector maps a foreign
        // payload onto a local target schema through ticket-04's ladder entry (the "ladder IS the wheel"
        // verdict). No TransformRegistry by default — a headless beam app has no custom-transform rung;
        // a host arms one by binding its own projector. Unschematized target → throws (ephemeral-only floor).
        $this->app->bind(ForeignSourceProjector::class, fn () => new LadderForeignSourceProjector);

        // The two-intensity shadow writer (ticket 06): projects → stamps provenance/tier → writes through
        // the ParticleWriter. It writes under a SourceGrant + SourceWriteGate at the call site (the host
        // passes the grant), so it composes the DEFAULT ParticleWriter here; only the tier chooses light vs
        // full intensity. A source can never write the local tier (guarded on the grant).
        $this->app->bind(ParticleShadower::class, fn ($app) => new ParticleShadower(
            $app->make(ParticleWriter::class),
            $app->make(SchemaTargetResolver::class),
            $app->make(ForeignSourceProjector::class),
        ));

        // The ownership / GC graph (ticket 08, ADR-0161 Position 3). The edge-store PORT binds to the
        // shipping Eloquent store whose cascade is a LIVE recursive CTE (NOT graphine's snapshot driver —
        // documented in OwnershipGraph). beam-core home: beam→graphine is legal and the graph is about
        // particles, but the cascade takes NO graphine dep (live CTE over beam's own table), so nothing is
        // added to beam's composer. NOT audit-lineage — the Lineage log (tower-core) is untouched.
        $this->app->bind(OwnershipEdgeStore::class, EloquentOwnershipEdgeStore::class);
        $this->app->bind(OwnershipGraph::class, fn ($app) => new OwnershipGraph(
            $app->make(OwnershipEdgeStore::class),
        ));

        // The READ seam mirroring the write pipeline (ticket 13, DESIGN §9). The DEFAULT hydrator is the
        // payload reader: it resolves a record → its projection Data class straight off beam's own
        // ParticleResourceRegistry (ADR-0156: the SchemaDataResolver port was retired; beam owns the
        // registry, so it reads it directly rather than deferring to a host binding), AND composes the
        // data-filters list query for any key with filter wiring behind it.
        //
        // ⚠️ That second half descended into the default on 2026-08-31
        // (particle-manifest-repatriation ticket 10) — see PayloadParticleReader's own docblock for the
        // argument. A host still binds over this port for a genuinely different read concern; the flagship
        // binds beam's own SourcedParticleHydrator router to send FOREIGN refs to a federated arm
        // (port-in-base / binding-in-host).
        //
        // Deliberately UNGUARDED, where tower wraps two of its bindings in `if (! $this->app->bound(…))`.
        // That idiom is for a LOWER tier laying a floor under a binding a higher tier may already have
        // made — "this adds a floor, it does not override". Beam is the bottom of this stack and its
        // `register()` is the floor, so a guard here would test a condition that is false by
        // construction. The two hosts were not adding a floor under beam; they were replacing a default
        // that was wrong, which a guard cannot express and cannot fix.
        $this->app->bind(ParticleHydrator::class, PayloadParticleReader::class);

        // Frame's agnostic ResourceRegistry port (ADR-0156: "frame has no concept of admin") is served by
        // the genuinely stateless {@see ParticleResourceRegistryAdapter} forwarder — it exists only because
        // PHP has no overloading (ParticleResourceRegistry's REST-facing `get(): ParticleResource` and the
        // port's `get(): ResourceDefinition` can't share a method name on one class), so every call passes
        // straight through to ParticleResourceRegistry's differently-named projection methods. A SINGLETON
        // so boot-time #[ParticleResource] discovery (packageBooted) persists across the request. Frame's
        // manifest machinery reads the port; it never imports this beam type (arrow points DOWN, beam → frame).
        $this->app->singleton(ParticleResourceRegistryAdapter::class);

        // ⚠️ It is ATTACHED as a member of `frame.resources`, not ALIASED onto the port (registry-kernel
        // 77). The alias made the container's answer for the port and the index's answer for the root two
        // different objects — the adapter holding 53 resources at `~/Herd/splicewire-app` beside a
        // freshly-constructed, empty `InMemoryResourceRegistry` owning the root — and it expressed "beam
        // supplies frame's resources" as a container binding that `popcorn:registries` and `routeTo()`
        // could not see. As a member the relationship is addressable at `frame.resources.beam`, a second
        // producer is expressible instead of silently overwriting this one, and the projection semantics
        // stay exactly where they belong: the index routes, the adapter projects.
        //
        // The closure is over the container SINGLETON above, deliberately — the index does not memoise
        // members, so a closure that constructs would hand out a fresh adapter per read.
        // `callAfterResolving`, not `afterResolving`: the latter only fires on FUTURE resolutions, so a
        // composite already built by an earlier provider would never learn about beam — the silent
        // half-wiring this file's own history is full of. This one fires immediately when the binding is
        // already resolved and registers the hook otherwise.
        $this->callAfterResolving(CompositeResourceRegistry::class, function (CompositeResourceRegistry $resources, $app): void {
            $resources->attach('beam', fn (): ParticleResourceRegistryAdapter => $app->make(ParticleResourceRegistryAdapter::class), by: 'splicewire/laravel-beam');
        });

        // The build-time #[ParticleResource] manifest cache (mirrors bootstrap/cache/packages.php). When it
        // exists, discoverResources() reads the cached class-strings instead of re-walking the filesystem
        // each boot; `splicewire:beam:frame:cache` writes it, `splicewire:beam:frame:clear` / `optimize:clear` remove it.
        $this->app->singleton(FrameResourceManifest::class, fn ($app) => new FrameResourceManifest($app));

        $this->app->bind(
            ResourceSchemaResolver::class,
            CollectionFormSchema::class,
        );

        // Beam supplies the default CRUD resolver. Filter capabilities are projected per resource
        // through ParticleResource::toResourceDefinition(), including a declared provider override.
        $this->app->bind(
            FrameResourceHandlerResolver::class,
            DefaultParticleResourceHandlerResolver::class,
        );

        // Frame's THIRD host-facing seam, and the one frame cannot answer for itself: may this actor
        // address this resource on the socket at all? Frame ships an OpenResourceAccessGate because a
        // frame-only host has no realms; beam owns realms and the membership authority, so beam binds
        // the refusing answer. Without this line `config('frame.realms')` stays what it was measured to
        // be on 2026-09-12 — a list that decided which links were DRAWN while `demo-member` read
        // /frame/resources/{users,teams,tenants} with 200. See RealmEntitlementResourceGate.
        //
        // Overridable the same way as the two above: a host provider registering later wins.
        $this->app->bind(ResourceAccessGate::class, RealmEntitlementResourceGate::class);

        // ...but FRAME's own default is not a host override. Frame binds its permit-everything
        // `OpenResourceAccessGate` in its register(), so whichever of the two providers the host's
        // discovery order runs LAST wins — measured in beam-ux's RealmDashboardTest, whose member got 200
        // over a green suite until frame's provider was listed first. Discovery order is not a decision a
        // host made, so once every provider has registered, frame's default is re-bound to the realm
        // gate; a host that bound its OWN gate is not frame's default and is left exactly as it stands.
        $this->app->booted(function (): void {
            if ($this->app->make(ResourceAccessGate::class) instanceof OpenResourceAccessGate) {
                $this->app->bind(ResourceAccessGate::class, RealmEntitlementResourceGate::class);
            }
        });

        // Frame's write gate asks a policy about the record a request names; frame alone can only look it
        // up unscoped, which found rows outside the caller's reach and answered 403 where the handler's
        // scoped lookup answers 404. Beam owns the declared row scope, so beam answers the lookup.
        $this->app->bind(WriteSubjectResolver::class, ParticleWriteSubjectResolver::class);

        // Frame's ACTION port (particle-operation-surface 21, ADR-0223): may this actor press a projected
        // `#[ParticleOp]`'s button? Beam answers with the rule the op's mount enforces. Frame binds a
        // deny-everything default in its own register(), so — exactly as for the access gate above —
        // discovery order would decide the winner; once every provider has registered, frame's default is
        // re-bound to beam's answer, and a host's own binding is left standing.
        $this->app->bind(ResourceActionAuthorizer::class, ParticleActionAuthorizer::class);
        $this->app->booted(function (): void {
            if ($this->app->make(ResourceActionAuthorizer::class) instanceof DenyingResourceActionAuthorizer) {
                $this->app->bind(ResourceActionAuthorizer::class, ParticleActionAuthorizer::class);
            }
            // Replace only Frame's concrete default; an explicitly supplied host authorizer remains authoritative.
            if (get_class($this->app->make(ResourceAuthorizer::class)) === ResourceAuthorizer::class) {
                $this->app->bind(ResourceAuthorizer::class, Particle\OwnedParticleResourceAuthorizer::class);
            }
        });
        $this->app->singleton(Particle\Backing\OwnedRecordExclusion::class);
        $this->app->tag(Particle\Backing\OwnedRecordExclusion::class, Collections\StandaloneRecordExclusion::class);

        // The projection of opted-in ops onto frame's `actions:` reads the router once per request.
        $this->app->scoped(ParticleResourceActions::class);

        // Tenant resolvability (realm-architecture ticket 08): the re-home of the retired
        // RealmDefinition::$tenancy flag. Default resolves the `tenant` realm when config('frame.tenancy')
        // is on; a satellite / differently-keyed host binds its own resolver.
        $this->app->bind(TenantResolver::class, ConfigTenantResolver::class);

        // The live tenancy TOPOLOGY port (ADR-0239, host-binding-seam ticket 01): is a central/tenant
        // split declared, is a tenant active NOW, which connection is central. `bindIf`, because the
        // tenancy package is the superseding binder (beam-tenancy plain-binds its stancl adapter over
        // this) and a core-only host still needs the central-shaped answers. Sibling of TenantResolver
        // above, which answers per-REALM resolvability; this one answers the process-wide moment.
        $this->app->bindIf(TenancyContext::class, CentralTenancyContext::class);

        // The realm registry is a SINGLETON (realm-architecture ticket 08 slice D): its ctor registers the
        // three imperative base realms (admin·tenant·user), and boot-time attributed-realm discovery
        // (packageBooted) augments THAT instance additively — so a resolved registry carries both the base
        // realms and any `#[Realm]`-declared ones. A capability package registering a realm from its own
        // provider mutates the same shared instance.
        $this->app->singleton(RealmRegistry::class, fn () => new RealmRegistry);

        // The realm OVERLAY registry (Frame OS ticket 14, ADR-0014 §A2) — the seam a capability/satellite
        // tier registers an ADDITIVE realm overlay through. A SINGLETON so a package registering an overlay
        // from its own provider mutates the shared instance the RealmManifestProjector reads BEFORE it
        // emits the manifest. beam knows only "overlays" here (keyed by realm key), never "satellites", so
        // the frame stays satellite-agnostic. Ships EMPTY ⇒ INERT: no overlay ⇒ the manifest is byte-for-
        // byte. Unlike RealmRegistry it has no realm-creation verb — an overlay can only enrich a realm
        // RealmRegistry already ships, never conjure a new realm/tile.
        $this->app->singleton(RealmOverlayRegistry::class, fn () => new RealmOverlayRegistry);

        // Flow catalog (browser-journeys 01/02) — `beam.flows`, the host-visible capability paths every
        // installed package declares. A SINGLETON so a package declaring its flows from its own provider
        // (through FlowCatalog::declare() under a ScopesRegistrant scope) mutates the one instance the
        // doctor, the browser-test helper, the docs generator and the listing read. Ships EMPTY ⇒ inert:
        // a host with no flow-shipping package has a legal, empty catalog.
        $this->app->singleton(FlowCatalog::class, fn () => new FlowCatalog);

        // Config Sections (ADR-0245) — the typed description of every config root a package or host declares,
        // served by the `beam-config` particle resource. A SINGLETON so a package (or the host) registering its
        // sections from its own provider mutates the instance the backing reads. Ships EMPTY ⇒ inert.
        $this->app->singleton(ConfigSectionRegistry::class, fn () => new ConfigSectionRegistry);
        // config-sections 05: the operator tier. The overlay is a process singleton because it carries the snapshot it
        // restores from; it never holds the config repository itself ({@see ConfigOverlay}).
        $this->app->singleton(ConfigOverrideCounter::class);
        $this->app->singleton(ConfigOverrideStore::class);
        $this->app->singleton(ConfigOverlay::class);
        // config-sections 07: the tenant tier, applied inside a tenant hop by beam-tenancy's bootstrapper. A process
        // singleton for the same reason; it keeps the central values it restores per repository, never a repository.
        $this->app->singleton(ConfigTenantOverlay::class);
        // The tenant-target answers the store caches per tenant frame are forgotten on stancl's own tenancy transitions,
        // whether or not the host lists the ladder bootstrapper (a worker without it would otherwise keep an answer for
        // the whole process). By event NAME: core takes no stancl dependency, and with no stancl they never fire.
        foreach (['Stancl\Tenancy\Events\TenancyInitialized', 'Stancl\Tenancy\Events\TenancyEnded'] as $transition) {
            Event::listen($transition, fn () => $this->app->make(ConfigOverrideStore::class)->forgetTenantTargets());
        }

        // The package-facing NAV SEAT registry. A `#[ParticleResource(section:)]` declaration says which
        // section a resource sits UNDER; until now nothing could SEAT that section, so 11 of the family's
        // 30 package-declared sections named a section no host hand-authored and were correctly declared
        // and invisible (measured 2026-09-05). A SINGLETON for the same reason RealmOverlayRegistry above
        // is one: a capability package declaring a seat from its own provider must mutate the instance a
        // beam-UX projector reads. Ships EMPTY ⇒ INERT — no seat ⇒ the host's hand-authored navigation is
        // byte-for-byte. And, like the overlay registry, it has no realm-creation verb: a seat for a realm
        // RealmRegistry does not ship is a silent no-op, never an error.
        $this->app->singleton(NavSectionRegistry::class, fn () => new NavSectionRegistry);

        // The per-realm presentation-override registry (RDU-03) — the overlay layer behind the `?realm`
        // seam. A SINGLETON hydrated at resolution from `beam.core.realm_resource_overrides` — the key
        // moved HOME to its reader (owner ruling 2026-10-18, architecture-pass A4-C5: frame shipped the
        // key but never read it; beam owns realm presentation, so beam ships it). Unset, the read falls
        // back to the retired `frame.realm_resource_overrides` spelling so hosts that still set it
        // (flagship, www — migration nominated in launch 00) stay green; the fallback retires when the
        // last host migrates. Ships EMPTY/unset, so it is INERT — identity projection in every realm —
        // until a host seeds real overlays. Beam's ParticleResourceRegistry applies it when it projects
        // a declaration for a realm; frame never sees it (the realm concept lives entirely in beam). A
        // host may also register overlays imperatively via
        // `->override($key, $realm, new RealmResourceOverride(...))`.
        $this->app->singleton(RealmResourceRegistry::class, function ($app) {
            // The registrant is the config key actually read, so the fallback names itself.
            $key = config('beam.core.realm_resource_overrides') !== null
                ? 'beam.core.realm_resource_overrides'
                : 'frame.realm_resource_overrides';

            return (new RealmResourceRegistry($app->make(RealmRegistry::class)))
                ->loadConfig((array) config($key, []), Registrant::fromConfig($key));
        });

        // The generic particle REST surface (promoted from splicewire-app, ADR-0116). The two declaration
        // registries are container singletons so the `Particle::mount()` / `Particle::ops()`
        // route macros (defined in packageBooted below) survive across the request; the DEFAULT response
        // seam is the neutral {@see ArrayResponseEnvelope} (a plain `{ data: … }` JsonResponse). A richer
        // host BINDS its own envelope adapter over its response DTO — and, when it subclasses the registries
        // for its own container FQN, re-aliases these singletons to the same instance (port-in-base /
        // binding-in-host).
        // The cross-package contribution registry (particle-contribution-seam ticket 04) — where a package
        // that owns a concern declares THAT concern's named slice of another package's read projection.
        // Bound in the REGISTER phase, like every other particle registry here, and that is load-bearing:
        // provider boot order is alphabetical and permanent, so a contributor (beam-commerce, position 4)
        // boots BEFORE the owner it contributes to (beam-tenancy, 13). Binding here makes `bound()` true
        // for every package at boot whatever the order, so the direct `make()->register()` idiom ticket 07
        // established is order-safe by construction. Ships EMPTY — inert until a package contributes.
        $this->app->singleton(ResourceContributionRegistry::class);

        // frame-foundation 93: beam's two context contributors are each their OWN scoped() binding, and
        // packageBooted() registers a factory for each in frame's `frame.context-contributors` registry
        // (`beam.contributions`, then `beam.collections`). Nothing binds frame's ResourceContextContributor
        // port. Collection selection is request-scoped because one Data class serves many schema stems;
        // frame still learns only the folded byNode map, not beam's producer internals.
        // ONE registry per container even where frame's provider is not loaded (beam boots without frame, ADR-0082;
        // frame's own `singleton()` binding wins where it is): otherwise each make() would autowire a fresh, empty one
        // and beam's registrations would never reach the manifest. Nothing is resolved before boot, so the order of
        // the two providers' register() phases does not matter.
        $this->app->singletonIf(ContextContributorRegistry::class);
        $this->app->scoped(ContributionContextNodes::class, fn ($app) => new ContributionContextNodes(
            $app->make(ResourceContributionRegistry::class),
            $app->make(WidgetContextProjector::class),
        ));
        $this->app->scoped(CollectionResourceContextNodes::class, fn ($app) => new CollectionResourceContextNodes(
            $app->make(Request::class),
            $app->make(CollectionSchemaResolver::class),
        ));

        // ⚠️ TWO realm-map seeds, and the second one exists so a host never re-binds this singleton
        // (particle-manifest-repatriation ticket 02). `frame.realms` is FRAME's config file: a host with
        // one membership fact to add had to publish and restate the whole map, which is restating in
        // order to extend — so `beam.core.resources.realm_map` is a purely ADDITIVE second source, unioned
        // in by the same idempotent method. Absent at 20 of the 21 `~/Herd` roots and inert when absent,
        // so membership is byte-for-byte unchanged wherever it is not declared. The imperative twin is
        // `app(ParticleResourceRegistry::class)->loadRealmMap([...])` from the host's own boot(); both
        // reach the SHARED instance, which is the point — a host that overrides this binding to change one
        // collaborator drops the ones added later. The flagship was the worked example (it passed one
        // argument where this passes two, so its registry ran with `contributions: NULL`); its override is
        // deleted as of particle-manifest-repatriation ticket 03, and it needed no replacement seam at all
        // because the seed it repeated is the `frame.realms` read on the line below.
        $this->app->singleton(ParticleResourceRegistry::class, fn ($app) => (new ParticleResourceRegistry(
            $app->make(RealmResourceRegistry::class),
            $app->make(ResourceContributionRegistry::class),
        ))
            ->loadRealmMap((array) config('frame.realms', []))
            ->loadRealmMap((array) config('beam.core.resources.realm_map', [])));
        $this->app->singleton(ParticleOperationRegistry::class);
        // The relative-edge registry (api-surface-coherence ticket 50) — the op registry's twin in shape
        // as well as in role, so the two migrate as one archetype when registry-kernel's
        // per-resource-registry sweep reaches beam.
        $this->app->singleton(ParticleRelativeRegistry::class);

        // The merge socket's plug board (root `beam.particle.merge`, composite-backing ticket 03) — the
        // strategies a `CompositeBacking` picks from by handle. A SINGLETON for the same reason the
        // capability registry below is one: a package that ships ranked fusion registers its plug from
        // its own boot, and an auto-resolved fresh instance per read would mean its write landed on an
        // object nobody reads. Beam's own `ordered` default is seeded in the registry's CONSTRUCTOR, not
        // from boot() — see the class docblock for the measurement that decided it.
        $this->app->singleton(MergeStrategyRegistry::class);

        // The gated-capability registry (root `beam.capabilities`, app ADR-0023). Bound HERE, by the
        // package that owns the root, because contributors now seed it from their OWN boot
        // (`Splicewire\Tower\TowerServiceProvider::packageBooted()`) instead of through a subclass
        // whose `registerDefaults()` hook the host had to remember to bind. A shared singleton is what
        // makes that seeding reach a reader: unbound, this class is auto-resolvable, so every
        // `app(CapabilityRegistry::class)` and every constructor injection would get a FRESH, EMPTY
        // registry and the contributor's writes would land on an object nobody reads — green suite,
        // empty registry. That was the live state before this binding: the flagship bound tower's
        // SUBCLASS, so `DefaultEntitlementGate` and `FreePlanEntitlementGate`, which type-hint THIS
        // class, were autowired an unseeded one and `get('schema.llm-migration')` answered null in a
        // host where the capability was registered.
        $this->app->singleton(CapabilityRegistry::class);

        // tutorial-dx 04: the one entitlement key universe. A singleton for the same reason as above: a package that
        // contributes keys (beam-accounts' bundles and grant sources) must reach the instance the gate and the can map read.
        $this->app->singleton(EntitlementKeyUniverse::class);
        // Its Gate::before is attached as the Gate is first resolved: the earliest a before callback can exist, so it
        // runs ahead of any added in a provider's boot (see registerEntitlementBefore() for why the order matters).
        // The credential-scope before (the permission cascade's CredentialScopeGate; fleet ADR 0006) rides the same
        // first-resolution hook, so it runs ahead of spatie's permission before and a host's superuser before (see
        // registerCredentialScopeBefore()).
        $this->callAfterResolving(Gate::class, function (Gate $gate): void {
            $this->registerCredentialScopeBefore($gate);
            $this->registerEntitlementBefore($gate);
        });
        // credential-scope 07 R1: a read the ResourceReadGuard admits without a narrowed Gate decision asks the
        // resource's `{key}.view` under a scope, so every registered particle resource offers that name to the widest
        // token set (read lazily: hosts and packages register resources after this provider).
        $this->callAfterResolving(DecisionNames::class, function (DecisionNames $names): void {
            $names->offer(fn (): array => array_map(
                static fn (ParticleResource $resource): string => "{$resource->key}.view",
                $this->app->make(ParticleResourceRegistry::class)->all(),
            ));
        });

        // The host's API taxonomy and the chain that resolves a route into it (api-surface-coherence 17).
        // Beam ships the registry EMPTY on purpose: a taxonomy belongs to the host, and seeding this
        // estate's roots from core would ship one host's engine names to every beam site — the mistake the
        // glob map it replaces warned about in its own header. A fresh beam host still groups its reference
        // correctly, off its declared particle resources, with no taxonomy config at all.
        $this->app->singleton(GroupRegistry::class, fn ($app) => new GroupRegistry(
            $app->make(ParticleResourceRegistry::class),
        ));
        // The wire envelope, resolved from `beam.core.http.envelope` (particle-manifest-repatriation
        // ticket 04). It used to be a bare `bind(ResponseEnvelope::class, ArrayResponseEnvelope::class)`,
        // with the richer shape reachable only by a HOST re-binding the port — and exactly one host in the
        // estate did, so the flagship answered `{ success, message, data }` and `~/Herd/tower` answered
        // `{ data }` off the same package and the same routes. A container bind is not auditable; a config
        // key is, which is what ResponseEnvelopeAudit now reports per host.
        //
        // Read INSIDE the closure, so the value is resolved at make() time rather than stamped at
        // register(). That is load-bearing for a package composing beam: `TowerServiceProvider` sets this
        // key from its own register phase, which runs AFTER beam's, and provider order must not be what
        // decides a wire contract — that is the defect this replaces, not a shape to reproduce.
        //
        // A bad class-string falls back rather than 500ing the whole particle surface; the audit is where
        // it is REPORTED. `bind`, not `singleton` — every envelope here is stateless.
        $this->app->bind(
            ResponseEnvelope::class,
            fn ($app) => $app->make(ConfiguredResponseEnvelope::resolve()),
        );

        // data-filters' model-resolver port (its ADR-0008). The foundation package declares the seam
        // and deliberately binds it NOWHERE — beam is the tier that knows ParticleResourceRegistry
        // exists, so beam supplies the adapter. What it buys: a `#[ResourceFilter]` may omit `model:`
        // and have it resolved from the `#[ParticleResource]` already declared under the same key,
        // instead of restating it. `bind`, not `singleton` — it is a stateless lookup over a registry
        // that is itself the singleton.
        $this->app->bind(ResourceModelResolver::class, ParticleResourceModelResolver::class);

        // The publishable-event catalog (api-surface-coherence ticket 40). A SINGLETON for the same
        // reason the particle registries are: a package provider registering an event type must land in
        // the instance `GET /hooks/events` reads. Constructed EMPTY — its registrars attach in beam's own
        // boot(), after resource discovery, because every registration validates its prefix against the
        // live resource keys and a fill at first-resolve would validate against whatever was registered
        // by then (registry-kernel ticket 07 D9, ticket 19 D3).
        $this->app->singleton(ResourceKeyOracle::class, fn ($app) => new ResourceKeyOracle($app));
        $this->app->singleton(EventTypeRegistry::class, fn ($app) => new EventTypeRegistry(
            $app->make(ResourceKeyOracle::class),
        ));

        // The route-metadata read seam (api-surface-coherence 126). The `…If` suffix is load-bearing: a
        // host that has already bound its own reader wins, which is the whole point of turning six
        // statics into a substitutable contract. `singleton` rather than `bind` because the default
        // implementation is pure and stateless — it takes a Route as an argument and holds nothing — so
        // one instance is as correct as N and cheaper. (Unlike the three binds below, which must NOT
        // memoise, because they read the live route table.)
        //
        // `BeamRouteAction`'s statics resolve THIS binding, so rebinding it also substitutes the front
        // door the two sibling repos (`splicewire/tower`, the flagship) still call.
        $this->app->singletonIf(RouteMetadataReader::class, RouteActionMetadataReader::class);

        // The converged per-resource discovery listing (api-surface-coherence 105, decided by 41 D1/D5/D6).
        // All three are plain binds, not singletons: the map is a READ over the live route table and
        // memoising it would hand a request the table as it stood at first resolve — which is precisely
        // the staleness a runtime listing exists to avoid.
        $this->app->bind(ResourceMountMap::class, fn ($app) => new ResourceMountMap(
            $app->make('router'),
            $app->make(RouteMetadataReader::class),
        ));
        $this->app->bind(RouteReachability::class, fn ($app) => new RouteReachability(
            $app,
            $app->make(Gate::class),
            (array) config('beam.core.discovery.probes', []),
        ));

        // particle-doctrine-convergence ticket 09: the cross-transport ability resolver + its ACTOR port.
        // `bindIf` on the port, because "who is acting" is the transport's answer to give: HTTP has the
        // guard (the default bound here — the only place ambient auth is read), while a transport with no
        // ambient user (MCP over stdio) binds its own. The resolver itself is transport-blind and stateless.
        $this->app->bindIf(ActorPort::class, GuardActorAdapter::class);
        $this->app->bind(AbilityResolver::class);
        // agreements 05: the SLOT defaults. With no seam installed, a declaration's own `requires:` slot refuses every
        // caller as an unknown (`unregistered`) Agreement; with no slot anywhere both answer exactly as the Null classes.
        // An agreements seam replaces them with a plain bind, and reads the slots through SlotRequirementDeclarations.
        $this->app->bindIf(Agreements\RequirementResolver::class,
            Agreements\SlotRequirementResolver::class);
        // agreements 04: which behaviors carry a Requirement; ParticleOperation::declaredErrors() implies errors:428 for
        // each.
        $this->app->bindIf(Agreements\RequirementDeclarations::class,
            Agreements\SlotRequirementDeclarations::class);
        $this->app->bind(Agreements\RequirementAdmission::class);
        // agreements 08: hosts with an agreements adapter may replace this one container port.
        // It is not a ParticleWriter registry; the no-op preserves existing writes by default.
        $this->app->bindIf(Agreements\AssentRecorder::class, Agreements\NullAssentRecorder::class);
        // agreements 15: a behavior may record a submitted member before its first irreversible effect,
        // then carry the opaque entry reference onto the record it creates later.
        $this->app->bindIf(Agreements\BehaviorAssentRecorder::class, Agreements\NullBehaviorAssentRecorder::class);
        // Seat declarations are registered by host navigation during boot and consumed later by
        // projection, I6 and the gate stage. They must share one registry-bearing instance.
        $this->app->singleton(SeatGate::class);

        // The client-SDK codegen's default tenant source: reads mounted particle routes off the live route
        // table (the `router` singleton) + resolves each route's output DTO via the resource registry (a CRUD
        // verb) or the operation registry (a named op's declared `output:` slot).
        $this->app->bind(ParticleRouteManifestSource::class, fn ($app) => new ParticleRouteManifestSource(
            $app->make('router'),
            $app->make(ParticleResourceRegistry::class),
            $app->make(ParticleOperationRegistry::class),
            $app->make(RouteMetadataReader::class),
        ));

        // The declaration `config('beam.client.sources')` never had. `RouteManifestSource` is an
        // interface over a realm-keyed config array, so registry-kernel ticket 21 had no class to hang
        // `#[IsRegistry]` on and left this beam-core registry `deferred` — the one descriptor of
        // nineteen with no home. The adapter closes it without moving the config key or touching a
        // single consumer (registry-kernel tickets 08 D6, 25).
        $this->app->singleton(RouteManifestSourceRegistry::class);

        // The schema-SOURCE factory registry (ADR-0192 §5, JN-15): a singleton any package's
        // provider pushes `(key, factory)` tiers into, so a package contributes a SchemaRegistry
        // tier without the host being edited. beam-core seeds the `fleet` tier itself — the
        // committed fleet-wide conformance artifacts (vocabularies), ordered ahead of `db` by the
        // default source list so a tenant registration can never shadow them (first-hit-wins).
        $this->app->singleton(SchemaSources::class, function () {
            $fleet = (string) config('beam.core.schema.fleet_path', 'schemas/fleet');
            $fleetDir = str_starts_with($fleet, '/') ? $fleet : resource_path($fleet);

            return (new SchemaSources)->register(
                'fleet',
                fn () => new FilesystemSchemaRegistry($fleetDir),
            );
        });

        // The audit scan-path contribution registry: a singleton any family package's provider pushes
        // `(controllersDir, routesDir)` pairs into so its HTTP surface joins the bypass/redundancy/
        // house-style sweeps alongside the host dirs — SchemaSources' idiom turned on audit scope.
        // Registered UNCONDITIONALLY (outside the surgeon-installed guard below): contributors push
        // during boot regardless of whether a sweep ever runs here.
        $this->app->singleton(AuditScanPaths::class);

        // GitRepoRegistrar (mirror-status-ui ticket 02, promoted here via surgeon:move): its own
        // in-process cache (N calls for the same repo within one request skip both the DB and the
        // shell-out) only helps if the container hands back the SAME instance — an explicit singleton,
        // not reflection-resolved fresh on every `make()`.
        $this->app->singleton(GitRepoRegistrar::class);

        // The beam-install self-registration manifest (ticket 08): a singleton every beam-* package
        // pushes its own install step into, from its own provider. beam-core never learns consumer names.
        $this->app->singleton(BeamInstallManifest::class);

        // The beam-doctor aggregation manifest (beam-ux-prototype-extract ticket 08): the doctor-side
        // twin of the install manifest — a singleton consumers push their own audits into, so one
        // `beam:doctor` run aggregates the whole family. beam-core's own audits stay hardcoded (coexist).
        $this->app->singleton(BeamDoctorManifest::class);

        // The shared static read both family-Tailwind audits sit on (audit-and-cadence-sidebar). It takes
        // the host base path + `beam.core.tailwind`, so the manifest can `make()` either audit with no
        // per-check wiring in the aggregating command — the PrototypeWiringAudit binding precedent.
        //
        // `bind`, deliberately, not `scoped`. It memoises its own filesystem read, which is exactly the
        // silhouette {@see UndescribedRegistryAudit} gates on — plural array state plus a read verb — and
        // as a `scoped()` it failed that audit's own dogfood assertion. It is NOT a registry: nothing
        // registers into it and it holds no keyspace, so declaring `#[IsRegistry]` to quiet the gate would
        // be a lie. A fresh instance per resolution is the honest shape and costs nothing (~40ms across 24
        // resolved packages at the flagship); the memo still serves the one audit run that owns it.
        $this->app->bind(FamilyTailwindScan::class, fn ($app) => new FamilyTailwindScan(
            $app->basePath(),
            (array) config('beam.core.tailwind', []),
        ));

        // The beam-seed self-registration manifest: the seed-side twin of the install/doctor manifests — a
        // singleton every beam-* package pushes its own SeedStep into, so one `splicewire:beam:seed` run
        // seeds the whole family's package-owned data. beam-core never learns a consumer's name; each step
        // may carry a config gate so a demo-only seeder fires only where its gate is on.
        $this->app->singleton(BeamSeedManifest::class);

        // Its twin, the Seeding Scenarios that choose which of those steps a run takes (seeding-scenarios 01).
        // beam-core ships the two every host has: `baseline`, and `local`, the one environment that gets demo
        // data by default. Any other environment gets `baseline` unless its host names a scenario for it
        // (owner ruling 5); a host's `config/beam/seed.php` overrides both.
        $this->app->singleton(SeedingScenarioRegistry::class, static fn (): SeedingScenarioRegistry => (new SeedingScenarioRegistry)
            ->register(SeedStep::BASELINE, new SeedingScenario(SeedStep::BASELINE), by: 'splicewire/laravel-beam')
            ->register('local', new SeedingScenario('local', include: [SeedStep::DEMO]), by: 'splicewire/laravel-beam'));

        // The index of indexes has MOVED to `Rushing\Popcorn\Registries\RegistryIndex`, bound by
        // `laravel-popcorn`'s own provider (registry-kernel tickets 04, 20, 21). Beam does not bind it: the
        // kernel owns the primitive, and a second binding here would be the estate deciding a registry's
        // lifetime from outside the package that owns it.

        $this->registerSurgeonAudits();
        $this->registerFacadeConformanceAudits();
        $this->registerRegistryConformanceAudits();
        $this->registerConformanceManifest();
    }

    /**
     * Make `central` resolve at a host that never defined it, by registering it as a copy of the
     * host's DEFAULT connection.
     *
     * HOMED IN CORE, moved here from beam-accounts by beam-facade ticket 96. The ruling is about
     * package layering, not about `central`: **the tier that DECLARES a pin owns making that pin
     * resolvable**, and core declares one — {@see CentralActivityLog} pins
     * `protected $connection = 'central'` (`@central-floor auth`), for the same reason the model
     * itself lives in core rather than in any one engine (its subjects span beam-accounts and
     * beam-tenancy, its consumers span tower and beam-workflows; core is the only tier all of them
     * already depend on). So this is not an auth-shaped default pushed into the layer below auth —
     * it serves core's OWN pin, and every other pin in the family inherits it for free.
     *
     * That inheritance is total, and it is what made the accounts home look sufficient for three
     * days. The estate's 20 live pins sit in six packages, and the four beyond core and accounts all
     * reach beam-accounts TRANSITIVELY — beam-commerce → beam-tenancy → beam-accounts, beam-embed →
     * beam-commerce/beam-tenancy → beam-accounts, tower directly. 96's census measured DIRECT
     * requires only and therefore read 7 pins as uncovered; the true uncovered surface was exactly
     * ONE, this package's, because core is the only tier that requires nothing.
     *
     * That one pin was live, not hypothetical (measured 2026-08-26): `CentralActivityLog::query()`
     * threw `InvalidArgumentException: Database connection [central] not configured.` at FIVE Herd
     * hosts installing beam-core without beam-accounts — beam-pilot-gcp-cloud-run, calcucrypt,
     * entreport, stephenrushing, thingsontv. A sixth, standwell, resolved only because it hand-copies
     * a `central` block, which is the drift-prone precedent this alias exists to retire. Leaving them
     * unaliased would have meant ruling those hosts misconfigured, and beam-facade ticket 26 already
     * ruled beamless / git-resolved site shapes SUPPORTED.
     *
     * Deliberately an ALIAS registered by the package, not a host-side duplicated connection block
     * (the standwell / splicewire-app precedent): Laravel has no connection aliasing, so every
     * hand-copied block drifts independently from the default it is supposed to mirror, and adopting
     * it means a 10-root retrofit plus a permanent scaffold obligation in four starters. Also
     * deliberately NOT a `getConnectionName()` override reading config — that converts the pin from a
     * property into a method, and `CentralPinJustificationAudit`'s `FORM_PROPERTY` stops matching it,
     * manufacturing the exact "a pin that does not look like a pin" failure the audit was built for.
     *
     * A multi-tenant broker that defines its own `central` block wins and is untouched. A
     * single-tenant host changes nothing and `central === default` silently. Runs in `register()`
     * (not boot) so the alias is in place before any provider's boot phase can resolve a model.
     *
     * Two no-op guards, both for hosts where a copy would be a lie rather than an alias: a host whose
     * `database.default` IS `central` has nothing to copy FROM (the missing block is the default block
     * — a real misconfiguration, and its own error message is more useful than ours), and a host whose
     * default connection has no config block at all is broken independently of this package.
     */
    protected function registerCentralConnectionAlias(): void
    {
        if (config('database.connections.central') !== null) {
            return;
        }

        $default = config('database.default');

        if ($default === null || $default === 'central') {
            return;
        }

        $block = config("database.connections.{$default}");

        if (! is_array($block)) {
            return;
        }

        config(['database.connections.central' => $block]);
    }

    /**
     * localization 07: the application's translator becomes {@see BeamTranslator}, the ladder every lookup walks (the
     * locale chain outside, the realm chain inside; ruling 05 §2). It is an `extend()` of the framework's own binding,
     * so the loader, locale and fallback the framework configured are kept, and `__()`, `trans_choice()`, Blade and the
     * validator all resolve this instance. Binding a host's translator from a package is a host-wide effect: the
     * README's install notes say so.
     *
     * - The default realm is read from the CURRENT request's `realm` route parameter at each lookup, never stored.
     * - A realm's stack comes from {@see RealmRegistry}; its configured resource label from {@see RealmResourceRegistry}
     *   at that realm's exact address, its own overlay only, never the stack-merged one.
     * - {@see TextNamespaces} owns translator namespaces (ruling 01 §3): a package shipping a `lang/` directory is
     *   hinted when the translator is first built, any other on first use.
     */
    protected function registerLocalization(): void
    {
        // localization 06 (ruling 03): request locale resolution. The three source slots default to "states no
        // language" until their owning package contributes an adapter (`bindIf`, so a package's binding wins in either
        // provider order): the person slot to beam-accounts (ticket 08), the tenant slot to the tenancy package
        // (ticket 36). The brand slot is beam's own config-backed adapter (ticket 11, REVIEW-B7 B1): it reads
        // `beam.localization.brand_default`, null when unset.
        $this->app->bindIf(PersonLocaleSource::class, NullLocaleSource::class);
        $this->app->bindIf(TenantLocaleSource::class, NullLocaleSource::class);
        $this->app->bindIf(BrandLocaleSource::class, ConfigBrandLocaleSource::class);
        // localization 37 (RULING-04 §4–§5): the ONE registry every package contributes its product-key adapters and
        // known-identity presenters to; persisted and broadcast lines render through it in the reader's scope.
        $this->app->singleton(Localization\Presentation\MessagePresenters::class);
        $this->app->bind(LocaleResolver::class);
        // SCOPED: an entered realm never outlives its request or job under Octane or a queue worker.
        $this->app->scoped(LocalizationContext::class);

        // localization 12: every key the host can emit, read from the booted registries each time it is asked for.
        $this->app->bind(KeyCatalog::class, static fn ($app): KeyCatalog => new KeyCatalog(
            $app->make(ParticleResourceRegistry::class),
            $app->make(ParticleOperationRegistry::class),
            $app->make(IdentifierLabels::class),
            $app->make(TextNamespaces::class),
            $app->make(FrameText::class),
            $app->langPath(),
            $app->make(Localization\Client\ClientCatalogResolver::class),
        ));
        // localization 16: per request (it reads the discovered catalog once, then memoizes catalogs in the cache store).
        $this->app->scoped(Localization\Client\ClientCatalogResolver::class);
        $this->app->bind(LangFileLines::class, static fn ($app): LangFileLines => new LangFileLines(
            $app->make(TextNamespaces::class),
            $app->langPath(),
        ));

        $this->callAfterResolving(ConfigSectionRegistry::class, static function (ConfigSectionRegistry $sections): void {
            $sections->section(
                LocalizationSection::class,
                owner: 'splicewire/laravel-beam',
                packageFile: dirname(__DIR__).'/config/beam/localization.php',
            );

            // config-sections ticket 13: beam's other shipped config roots.
            foreach ([
                'beam/core' => BeamCoreSection::class,
                'beam/client' => BeamClientSection::class,
                'beam/brand' => BeamBrandSection::class,
                'beam/seed' => BeamSeedSection::class,
                'webhooks' => WebhooksSection::class,
            ] as $file => $section) {
                $sections->section($section, owner: 'splicewire/laravel-beam', packageFile: dirname(__DIR__)."/config/{$file}.php");
            }
        });

        $this->app->singleton(TextNamespaces::class, fn ($app): TextNamespaces => TextNamespaces::fromComposer(
            self::vendorDirectory($app->basePath()),
            self::rootComposerJson($app->basePath()),
            // The CURRENT translator at each hint, not the one that existed when this was built.
            static fn () => $app->make('translator'),
        ));

        $this->app->extend('translator', function ($translator, $app) {
            if ($translator instanceof BeamTranslator) {
                return $translator;
            }

            $beam = new BeamTranslator($translator->getLoader(), $translator->getLocale());
            $beam->setFallback($translator->getFallback());

            $beam->resolveRealmsUsing(
                static function () use ($app): ?string {
                    // localization 06: a scope that entered a realm (a job, a delivery, a captured emit point) is the
                    // answer, a null realm included (the base). Only without one does the request's route speak.
                    [$entered, $realm] = $app->make(LocalizationContext::class)->realm();
                    if ($entered) {
                        return $realm;
                    }
                    if (! $app->bound('request')) {
                        return null;
                    }
                    $route = $app['request']->route();
                    // Off HTTP (a job, a command, a test) the route can be present but never bound, and
                    // Route::parameter() then throws "Route is not bound.": that is no realm, so the base answers.
                    $realm = $route === null || ! $route->hasParameters() ? null : $route->parameter('realm');

                    return is_string($realm) ? $realm : null;
                },
                static fn (string $realm): array => $app->bound(RealmRegistry::class)
                    ? (array) ($app->make(RealmRegistry::class)->tryResolve($realm)->stack ?? [])
                    : [],
            );

            $beam->resolveRealmLabelsUsing(static function (string $realm, string $resourceKey) use ($app): ?string {
                if (! $app->bound(RealmResourceRegistry::class) || Key::tryParse($realm.'.'.$resourceKey) === null) {
                    return null;
                }
                $override = $app->make(RealmResourceRegistry::class)->tryResolve($realm.'.'.$resourceKey);

                return $override instanceof RealmResourceOverride ? $override->label : null;
            });

            return $beam;
        });

        // localization 09: laravel-data-schemas' display-text hook (class and enum titles, a class's description, enum
        // case labels) resolves through the ladder. Its `singletonIf` identity default yields to this binding.
        $this->app->singleton(DeclaredText::class);
        $this->app->singleton(SchemaText::class, BeamSchemaText::class);

        // localization 10: laravel-frame's widget-context label hook (a column's header) resolves by ruling 01 §6.
        // Its `singletonIf` identity default yields to this binding.
        $this->app->singleton(WidgetLabel::class, BeamWidgetLabel::class);

        // Packages shipping a `lang/` directory are hinted as soon as the translator exists (never refusing at boot).
        $this->app->afterResolving('translator', function ($translator, $app): void {
            if ($translator instanceof BeamTranslator) {
                $app->make(TextNamespaces::class)->hintShipped();
            }
        });

        // localization 12: a namespaced key with no line fails a test. Applied on every resolution of the translator,
        // since a test that swaps the lang path forgets it; read at each miss, so a test can switch it off.
        $this->app->afterResolving('translator', static function ($translator, $app): void {
            if (! $translator instanceof BeamTranslator) {
                return;
            }
            $translator->handleMissingKeysUsing(static function (string $key, array $replace, ?string $locale) use ($app): string {
                $switch = config('beam.localization.throw_on_missing_key');
                if (((bool) ($switch ?? $app->runningUnitTests())) && MissingTranslationKey::guards($key, $app->make(TextNamespaces::class))) {
                    throw MissingTranslationKey::for($key, $locale ?? (string) $app->getLocale());
                }

                return $key;
            });
        });
    }

    /**
     * localization 06 (ruling 03 §2, §4): `Number` follows the application locale, and every HTTP request answers
     * inside a {@see LocaleScope}.
     *
     * `ResolveLocale` is placed twice. Prepended to the GLOBAL stack, it runs before routing and before the session, so
     * a 404, a 419 or an early 401 renders in the reduced resolver's language. Appended to the `web` and `api` groups,
     * it runs once the session has started, so the person's saved preference and the request's credential count; it
     * nests inside the global scope and restores to it.
     */
    protected function bootLocalization(): void
    {
        // `App::setLocale()` moves the translator and Carbon (LocaleUpdated) but never `Number`'s static locale.
        Event::listen(LocaleUpdated::class, static function (LocaleUpdated $event): void {
            Number::useLocale($event->locale);
        });

        $kernel = $this->app->bound(HttpKernel::class) ? $this->app->make(HttpKernel::class) : null;
        if ($kernel !== null && ! $kernel->hasMiddleware(ResolveLocale::class)) {
            $kernel->prependMiddleware(ResolveLocale::class);
        }

        // Only groups the host has: pushing to a missing one would create it.
        //
        // The group entry goes into the KERNEL's own group list whenever the kernel keeps one. The kernel is the source
        // of truth for the router's groups: every kernel mutator (`appendMiddlewareToGroup`, `prependToMiddlewarePriority`,
        // `setMiddlewareGroups`, …) ends in `syncMiddlewareToRouter()`, which rewrites the router's groups from the kernel's
        // lists. A router-only push is therefore dropped by any provider that mutates the kernel after this one boots.
        // laravel-beam-tenancy's `makeTenancyMiddlewareHighestPriority()` does exactly that, so on a tenancy host
        // (commerce) the person's saved language was never applied (localization 44a; 06/36 follow-up).
        // `appendMiddlewareToGroup` is in_array-guarded and syncs to the router itself, so nothing is registered twice.
        $router = $this->app->make(Router::class);
        $groups = $kernel instanceof FoundationHttpKernel ? $kernel->getMiddlewareGroups() : null;
        foreach (['web', 'api'] as $group) {
            if ($groups !== null && array_key_exists($group, $groups)) {
                $kernel->appendMiddlewareToGroup($group, ResolveLocale::class);
            } elseif ($router->hasMiddlewareGroup($group)) {
                $router->pushMiddlewareToGroup($group, ResolveLocale::class);
            }
        }

        // localization 45: a route's `auth:sanctum` is ROUTE middleware, which runs after the group's, so the group entry
        // above saw no bearer request's person. In the priority list, right after the session and authentication, the
        // router sorts every authenticating middleware ahead of it, whatever order a host gives its api group or its
        // routes, and still ahead of route-model binding, so a missing record's 404 answers in the person's language.
        // `addToMiddlewarePriorityAfter` is in_array-guarded and syncs the router, and lands after the LAST anchor present;
        // a list with none of them appends. An older host kernel lists the `Authenticate` class, not the interface.
        if ($kernel instanceof FoundationHttpKernel) {
            $kernel->addToMiddlewarePriorityAfter(
                [StartSession::class, AuthenticatesRequests::class, Authenticate::class],
                ResolveLocale::class,
            );
        }
    }

    /**
     * agreements 07 (ADR-0247 amendment 07; lead rulings Q-07b, Q-07c): an ordinary route requires an Agreement.
     *
     * - `agreement` aliases {@see RequireAgreement}: `->middleware('agreement:terms')` on a NAMED route declares a
     *   Requirement for `route:{name}`.
     * - {@see EnforceRouteRequirements} joins the host's `web` and `api` groups (only groups the host has; through the
     *   kernel, as localization does above, so a later kernel mutation can't drop it), so a Requirement a provider
     *   attaches to `route:{name}` gates that route without editing it. Inert for an undeclared route.
     * - Both sit in the priority list after the session, authentication AND route-model binding, so the route's own
     *   `auth` refuses a guest first and the subject parameter is the bound record.
     * - The route declarations are memoised per request, job or console command ({@see RouteRequirementIndex};
     *   credential-scope 18), in a stack of frames, each starting EMPTY. A request (routing, Octane's
     *   `RequestReceived`; one frame per request object) opens a top-level frame, clearing the stack, so successive
     *   requests sharing one route collection (an Octane worker) never read each other's map. A `JobProcessing` nests
     *   on the `sync` connection (inside its dispatcher: a request, a command, a job) or under a request frame, and is
     *   top-level otherwise (a worker's job); a `CommandStarting` nests. Each close
     *   (`RequestHandled`, Octane's `RequestTerminated`, `JobProcessed`, `JobFailed`, `JobExceptionOccurred`,
     *   `CommandFinished`) pops its own unit's frame and restores the enclosing one, so a nested unit keeps its
     *   parent's memo. Octane's events are listened to by name, so beam does not depend on Octane.
     */
    protected function bootRouteRequirements(): void
    {
        Event::listen(\Illuminate\Routing\Events\Routing::class, static fn (\Illuminate\Routing\Events\Routing $event) => RouteRequirementIndex::openRequest($event->request));
        Event::listen(\Illuminate\Foundation\Http\Events\RequestHandled::class, static fn (\Illuminate\Foundation\Http\Events\RequestHandled $event) => RouteRequirementIndex::close($event->request));
        Event::listen('Laravel\\Octane\\Events\\RequestReceived', static function (object $event): void {
            if (isset($event->request) && is_object($event->request)) {
                RouteRequirementIndex::openRequest($event->request, $event->sandbox ?? null);
            }
        });
        Event::listen('Laravel\\Octane\\Events\\RequestTerminated', static function (object $event): void {
            if (isset($event->request) && is_object($event->request)) {
                RouteRequirementIndex::close($event->request, $event->sandbox ?? null);
            }
        });
        Event::listen(JobProcessing::class, static fn (JobProcessing $event) => RouteRequirementIndex::openJob($event->job, connection: $event->connectionName));
        foreach ([JobProcessed::class, JobFailed::class, JobExceptionOccurred::class] as $end) {
            Event::listen($end, static fn (JobProcessed|JobFailed|JobExceptionOccurred $event) => RouteRequirementIndex::close($event->job));
        }
        Event::listen(CommandStarting::class, static fn (CommandStarting $event) => RouteRequirementIndex::open($event->input));
        Event::listen(CommandFinished::class, static fn (CommandFinished $event) => RouteRequirementIndex::close($event->input));

        $router = $this->app->make(Router::class);
        $router->aliasMiddleware(RequireAgreement::ALIAS, RequireAgreement::class);

        $kernel = $this->app->bound(HttpKernel::class) ? $this->app->make(HttpKernel::class) : null;
        $groups = $kernel instanceof FoundationHttpKernel ? $kernel->getMiddlewareGroups() : null;
        foreach (['web', 'api'] as $group) {
            if ($groups !== null && array_key_exists($group, $groups)) {
                $kernel->appendMiddlewareToGroup($group, EnforceRouteRequirements::class);
            } elseif ($router->hasMiddlewareGroup($group)) {
                $router->pushMiddlewareToGroup($group, EnforceRouteRequirements::class);
            }
        }

        if ($kernel instanceof FoundationHttpKernel) {
            foreach ([EnforceRouteRequirements::class, RequireAgreement::class] as $gate) {
                $kernel->addToMiddlewarePriorityAfter(
                    [StartSession::class, AuthenticatesRequests::class, Authenticate::class, SubstituteBindings::class],
                    $gate,
                );
            }
        }
    }

    /**
     * config-sections 05 (ADR-0245 §9; PRD §Overlay application): the operator tier's published overrides are applied
     * from THREE hooks, each keyed by the one published-version counter, so a publish reaches the next request, job and
     * command with no deploy and no restart:
     *
     * - a `CommandStarting` listener, so a console command (a queue worker and the scheduler among them) starts on the
     *   published values;
     * - global middleware ({@see ApplyConfigOverrides}), prepended so routing and the session read them;
     * - a `JobProcessing` listener, so a long-lived worker re-applies before its next job when the counter moved.
     *
     * Boot itself reads nothing (config-sections 05b, qitem-20261118065332-ac9fb949): the operator tier lives on the
     * NAMED `central` connection, and resolving it at boot makes and caches its PDO on whatever env says before a host
     * (a TestCase pinning central to its test database) can repoint it. Every hook runs after boot, on the connection
     * as the host left it. An application that boots and runs no command, request or job (a bare test application)
     * reads the package and host tiers until its first sync.
     *
     * Two limits follow from the command hook. Laravel routes Symfony's console events to `CommandStarting` only when
     * `runningUnitTests()` is false, which is `APP_ENV !== 'testing'` (Foundation\Application::runningUnitTests()). So
     * a command run under APP_ENV=testing, a real `php artisan` run included, does not sync at its start; its requests
     * and jobs still do (the middleware, `JobProcessing`). And an object a command builds BEFORE `CommandStarting` (a
     * constructor injection, such as `queue:work`'s Worker and its cache repository) keeps the config it was built
     * with, without the operator tier, until the process restarts. Config read on each use, as each job does, is not
     * affected.
     *
     * None of them can fail boot or a request ({@see ConfigOverlay::sync()}): a counter cache that cannot be read is
     * skipped and the published layer read uncached, so the operator tier still applies; only an override store that
     * cannot be read falls back to the package and host tiers (root ruling df42bf60, amending PRD:224).
     */
    protected function bootConfigOverrides(): void
    {
        // `config:cache` (and `optimize`, which runs it) builds a FRESH application and caches its configuration; that
        // application boots and runs no command, so no hook applies the operator tier into the cached file. The guard
        // keeps the caching process itself off the store too ({@see ConfigOverlay::cachesConfiguration()}).
        Event::listen(CommandStarting::class, static function (): void {
            if (! ConfigOverlay::cachesConfiguration()) {
                app(ConfigOverlay::class)->sync();
            }
        });

        Event::listen(JobProcessing::class, static function (): void {
            app(ConfigOverlay::class)->sync();
        });

        if ($this->app->bound(HttpKernel::class)) {
            $kernel = $this->app->make(HttpKernel::class);
            if (! $kernel->hasMiddleware(ApplyConfigOverrides::class)) {
                $kernel->prependMiddleware(ApplyConfigOverrides::class);
            }
        }
    }

    /**
     * The directory composer installed this host's packages into, from the registered loaders, never from the
     * file that won the `ClassLoader` definition ({@see ComposerVendorDirectory}).
     */
    private static function vendorDirectory(?string $basePath = null): string
    {
        return ComposerVendorDirectory::resolve($basePath);
    }

    /** The root package's composer.json: the host application, or the package itself under its own tests. */
    private static function rootComposerJson(?string $basePath = null): string
    {
        return dirname(self::vendorDirectory($basePath)).'/composer.json';
    }

    /**
     * The facade-conformance regime (beam-facade tickets 10 and 19): five single-purpose audits that keep
     * the four-method surface from un-collapsing, split across two substrates because **each substrate can
     * only do half the job**. Surgeon hardcodes the `php` extension in `AuditEngine::phpFilesIn()` and is
     * structurally blind to the `.php.stub` population one of the checks is entirely about; a plain
     * {@see DoctorAudit} is text-level and cannot answer the position-of-hit question that
     * ticket 04's `SchemaTargetResolver` rejection turns on. So the stub and config checks are doctor-side
     * and unconditional, and the three shape checks are surgeon-side behind the same
     * `interface_exists()` guard every other surgeon audit here uses.
     *
     * ## One registration block, five siblings, all advisory
     * The estate's ~30 audits are single-purpose with one check key each, and this follows that: five keys,
     * five `order` slots, each independently promotable to `gate: true` later. **None gates.**
     *
     * **Six as of beam-facade ticket 30** — {@see UnguardedCreateAudit} joined the block without being a
     * facade check at all, because what it shares with the five is the *scope*, which is the expensive
     * part. Read the regime as "beam's static, host-scoped conformance checks" rather than as five things
     * about the facade; the same is already true of {@see KeyTypeConformanceAudit} below. Precedent is
     * lopsided — two audits in the estate are `gate: true`, both in {@see registerRegistryConformanceAudits()}
     * and both carrying an in-code justification for the exception — and the specific argument here is that
     * ticket 10's census measured 238 naive flags across 16 repos on day one. That is how a check gets its
     * floor bumped and then deleted. Gating stays available to *callers*: ticket 07 made the old bridge
     * audit a gate on every sweep unit without it being registered as one.
     *
     * **This is what supersedes `StaticBridgeAudit`**, which ticket 18 deleted with the bridge itself.
     * Registering the replacement in the same release is what keeps the estate from ever being without a
     * facade signal — the sequencing ticket 10 §6 chose when it put this after the cutover.
     *
     * The {@see FacadeConformanceScope} is a **singleton** on purpose: it memoizes one filesystem walk that
     * four of the five audits share. Doctor already OOMs at the default 128 MB `memory_limit` inside
     * `HouseStyleStripOperation::plan()` (ticket 18 §5), so five independent walks of a host's tree plus
     * every overlaid family package was not an acceptable cost. The scope also does the cheap prefilter, so
     * only a couple of dozen files estate-wide are ever parsed.
     */
    protected function registerFacadeConformanceAudits(): void
    {
        $this->app->singleton(FacadeConformanceScope::class, fn () => FacadeConformanceScope::forApp());

        // Doctor side — unconditional. A stub that names the deleted bridge breaks a host at publish time
        // whether or not that host ever installed surgeon, and a config template that calls the facade
        // fatals at `config:cache` in any host at all.
        $this->app->bind(StubStaticReferenceAudit::class, fn ($app) => new StubStaticReferenceAudit(
            $app->make(FacadeConformanceScope::class),
        ));
        $this->app->bind(ConfigFacadeReferenceAudit::class, fn () => ConfigFacadeReferenceAudit::forApp());

        // The sixth audit (beam-facade tickets 22 Q8a and 30). Not a facade check — it watches the
        // migration-collision family that 27–29 closed at its mechanism — but it shares this scope: the
        // memoized walk, the symlink resolution-mode rule and the published-copy exclusion are the same
        // rules, and a second walk is the one cost 19's construction was most careful about. Doctor-side
        // and unconditional for StubStaticReferenceAudit's reason: the population is `.php.stub`, which
        // surgeon cannot see, and an unguarded create damages a host whether or not it installed surgeon.
        $this->app->bind(UnguardedCreateAudit::class, fn ($app) => new UnguardedCreateAudit(
            $app->make(FacadeConformanceScope::class),
        ));

        // The key-type conformance check is unconditional and NOT part of the facade regime — it is
        // registered here only because this is where beam's static, host-scoped schema checks live. It
        // reports a defect already present in a schema rather than a style drift: a primary key and the
        // model that reads it disagreeing, a foreign key that will not constrain, or an identity table
        // keyed against the estate's uuid convention. Advisory like the rest, but a finding here is worth
        // acting on the day it appears.
        $this->app->bind(KeyTypeConformanceAudit::class, fn () => KeyTypeConformanceAudit::forApp());

        // A `config()` read whose ROOT nothing loaded resolves to null, silently and forever. The estate
        // has produced that bug four times in four packages (beam-commerce's webhook route, beam-mdx's
        // whole suite, beam-workflows' BootTest, and — the argument for a mechanical check over a
        // convention — beam-commerce's own REGRESSION TEST for the first occurrence, which kept passing
        // through the second because it set the same wrong key the broken route read). The predicate is
        // runtime truth rather than a naming rule: it asks the config repository which roots are loaded,
        // so it needs no list to maintain and cannot go stale as packages are added.
        $this->app->bind(DeadConfigKeyAudit::class, fn () => new DeadConfigKeyAudit);

        // The other half of the convergence story, and the one no instrument reported until now
        // (beam-facade ticket 109). `ConvergencePreflight` refuses to rehearse a body it cannot prove is
        // a pure convergent declaration — correctly, since a rehearsal neutralises convergent guards and
        // NOTHING else — but that refusal was only visible to an operator mid-install, and there is no
        // report-only entry point to the preflight. So "how much of this host is unmeasured" was a number
        // each session rediscovered by installing. Both instruments now hold ONE predicate
        // ({@see RehearsalSafety}); a second copy would drift, which is the mistake 28 already paid for.
        // Advisory, permanently: whether a raw-DDL stub is published HERE is a fact about the host's
        // composition, and the DDL itself is ruled legitimate.
        $this->app->bind(UnrehearsableStubAudit::class, fn ($app) => new UnrehearsableStubAudit(
            MigrationFiles::pathsFor($app),
        ));

        // The THIRD scoping, and the one 108 found nothing in the estate had (beam-facade ticket 182).
        // The two above read the published copies and the templates respectively; neither rehearses a
        // PACKAGE STUB against the live database. A host that overrides a package's shape with its own
        // published copy takes that stub out of `MigrationFiles` forever, so the preflight rehearses the
        // override, passes, and says nothing about the package declaration sitting one republish away
        // from a tier-three throw. Advisory permanently: the live shape is a fact about the host, and
        // the overrides this reports at audiostud are the estate's shape-ownership mechanism working.
        $this->app->bind(PackageStubConflictAudit::class, fn () => PackageStubConflictAudit::forApp());

        // The FOURTH convergence instrument, and the one no tier below beam can build (beam-facade
        // ticket 187). `ColumnTypeEquivalence::matches()` answers `null` for a pairing it has no mapping
        // for, and `ConvergentTable` reports that as `unverified` rather than guessing. Surgeon's
        // `unmapped-convergent-type` answers which declared TYPES those are from stub text — reaching
        // the beamless `rushing/*` packages this cannot — and stops where a text scan must, because
        // pairing a type with a live COLUMN means executing the declaration. That is `MigrationRehearsal`,
        // which lives here, and surgeon's `mustNotRequire` names `splicewire/*`. Advisory permanently:
        // whether a table holds rows HERE is a host fact, and this estate has already paid once for a
        // host-dependent throw.
        $this->app->bind(UnverifiedOnPopulatedTableAudit::class, fn () => UnverifiedOnPopulatedTableAudit::forApp());

        // The registry projection both the command and the disagreement audit read. Bound explicitly
        // rather than left to autowiring so the HANDLER column is filled from whatever resolver this host
        // ended up with — beam's OOTB default, or the bespoke map an app provider bound over it.
        $this->app->bind(ResourceRegistryReport::class, fn ($app) => new ResourceRegistryReport(
            $app->make(ParticleResourceRegistry::class),
            $app->make(FrameResourceHandlerResolver::class),
        ));
        $this->app->bind(ParticleCapabilityDisagreementAudit::class, fn ($app) => new ParticleCapabilityDisagreementAudit(
            $app->make(ResourceRegistryReport::class),
        ));

        // Where each registered resource is SERVED — the port the registry backing
        // (`Particle\Registry\ResourceRegistryBacking`) asks per row. `bindIf`, because the route leaves and the
        // navigation seats are a host's IA: beam answers only the realm half (membership, central, needs a
        // tenant) and a host binds a subclass that fills in its own leaves.
        $this->app->bindIf(ResourceSurfaceLocator::class, RealmResourceSurfaceLocator::class);

        $manifest = $this->app->make(BeamDoctorManifest::class);
        $manifest->register('splicewire/laravel-beam', KeyTypeConformanceAudit::class);
        $manifest->register('splicewire/laravel-beam', DeadConfigKeyAudit::class);
        // config-sections 06: every merged key under a declared root is described, and no provider reads a live key
        // during boot. Gates since ticket 13 (root 78a46792): a Fail from either stops the doctor.
        $manifest->register('splicewire/laravel-beam', ConfigSectionCoverageAudit::class, gate: true);
        $manifest->register('splicewire/laravel-beam', BootReadConfigAudit::class, gate: true);
        // config-sections 21 (lead LANE-A-0420): a published row written through a list index no longer applies; name it.
        $manifest->register('splicewire/laravel-beam', ConfigStoredListRowAudit::class);
        // env-inventory 02: a new env key carries its config file's prefix. Advisory, beside the two above.
        $manifest->register('splicewire/laravel-beam', EnvPrefixAudit::class);
        $manifest->register('splicewire/laravel-beam', StubStaticReferenceAudit::class);
        $manifest->register('splicewire/laravel-beam', ConfigFacadeReferenceAudit::class);
        $manifest->register('splicewire/laravel-beam', UnguardedCreateAudit::class);
        $manifest->register('splicewire/laravel-beam', UnrehearsableStubAudit::class);
        $manifest->register('splicewire/laravel-beam', PackageStubConflictAudit::class);
        $manifest->register('splicewire/laravel-beam', UnverifiedOnPopulatedTableAudit::class);
        // An operation whose `ability:` is `null` is UNDECLARED, not decided — the residue
        // particle-operation-surface ticket 03 named and could not close in one act without 403ing
        // fourteen shipped endpoints. Registry-side rather than static: the question is what THIS host
        // mounted, and the count is the gate the `null` → derived-permission-name flip waits on.
        $manifest->register('splicewire/laravel-beam', UngatedOperationAudit::class);
        // tutorial-dx 04: an `entitlement:{key}` referenced but known to no source. Static and advisory: the deny stands,
        // this only names it, and every finding says which references it cannot see.
        $manifest->register('splicewire/laravel-beam', UndefinedEntitlementKeyAudit::class);
        // app-walkthrough APP-08 (APP-11): the hand-written trio write routes nothing gates. Advisory, per host.
        $manifest->register('splicewire/laravel-beam', UngatedWriteAudit::class);
        $manifest->register('splicewire/laravel-beam', IdentifierLabelAudit::class);
        // The `kind: Write` half of the audit above, split out and GATING (particle-write-surface 02).
        // A write operation naming no `ability:` is the one member of that residue with no legitimate
        // reading — a Read's gate is its query scope, a Write's is nothing — and "did this declaration
        // name an ability" is answerable without knowing which host would load it, which is exactly the
        // class AGENTS.md licenses to be fatal. It gates here rather than throwing at registration
        // because a boot throw over a registry fact is what took `~/Herd/tower` off the air; measured
        // 2026-08-31, all 15 `~/Herd/*` roots that resolve this registry read zero, so the promotion
        // refuses the next one and fails nothing that exists. Split from its sibling rather than
        // branching on severity inside it: the gate flag is per REGISTRATION, so one class would fail
        // the legitimate `kind: Read` residue at `--floor=warn`.
        $manifest->register('splicewire/laravel-beam', UngatedWriteOperationAudit::class, gate: true);
        // agreements 04: a behavior the host attached a Requirement to whose author declared a DIFFERENT 428 body. The
        // controller throws on that op the first time a requirement is outstanding, so it gates; under the Null port it
        // has no population and passes.
        $manifest->register('splicewire/laravel-beam', RequirementRefusalDeclaredAudit::class, gate: true);
        // agreements 05: a `requires:` slot while beam's slot resolver is still bound refuses every caller as an unknown
        // Agreement. One reading and a host remedy (install the seam or drop the slot), so it gates; no slot ⇒ pass.
        $manifest->register('splicewire/laravel-beam', UnseamedRequirementSlotAudit::class, gate: true);
        $manifest->register('splicewire/laravel-beam', UnnamedRequirementRouteAudit::class, gate: true);
        // The `input:` twin of the audit above (api-surface-coherence 117). Two checks from one class,
        // because the axes are decoupled: the RESOURCE axis counts REACHABLE write mounts, derived from
        // the router every run — a declaration count reports the 22-route saved-filters sub-surface and
        // cries wolf — while the OPERATION axis is registry-side, since every mounted op reads its
        // declaration unconditionally. Warn on both; the `null` → `false` flip is what they gate.
        $manifest->register('splicewire/laravel-beam', UndeclaredInputAudit::class);
        // The `output:` twin of the audit above (api-surface-coherence 127). Two checks again, but here
        // the split is two DIRECTIONS of one axis rather than two axes, and they scope to different kinds:
        // `respond:` with no `output:` is universal (`finish()` consults the projector on all four kinds),
        // while `output:` with no `respond:` is TASK-only (only a Task has a `{ queued: … }` default that
        // contradicts the declaration — 18 of the flagship's 20 Read/Write/Stream ops declare `output:`
        // with no projector and are correct to). Warn, and registry-side only: both live offenders are
        // provider CLOSURES a static scan structurally cannot see, and all five respond-bearing attributed
        // op classes estate-wide already declare, so the static twin has no population to read.
        $manifest->register('splicewire/laravel-beam', UndeclaredOutputAudit::class);
        // The `affordance:` twin (particle-operation-surface 21, ADR-0223): Write ops that never said whether
        // frame draws them, counted warn-level on the same schedule, plus declared affordances frame cannot
        // place (a `ParentSubject` op). Registry-side, like the two above.
        $manifest->register('splicewire/laravel-beam', UndeclaredAffordanceAudit::class);
        // The `agent:` twin (ai-maturity-angle 09): admissible ops and resources that never said whether the
        // generic record tools offer them, counted warn-level on the same schedule.
        $manifest->register('splicewire/laravel-beam', UndeclaredAgentOfferAudit::class);
        $manifest->register('splicewire/laravel-beam', FramedDeclarationAudit::class, gate: false);
        $manifest->register('splicewire/laravel-beam', FrameWireKeysAudit::class, gate: false);
        $manifest->register('splicewire/laravel-beam', UndeclaredOperationSummaryAudit::class);
        // A declared `IdConstraint` measured against the model's REAL key type
        // (particle-operation-surface 14 gate 1). Advisory, because a key type is a fact about the
        // HOST and not grammar a package's declaration could have gotten right blind — and registry-
        // side, because only a booted host knows which concrete model the declaration resolved to.
        // Its reading is the precondition for gate 3: `Ulid`/`Int` stay inert until this reads zero.
        $manifest->register('splicewire/laravel-beam', ParticleIdConstraintKeyTypeAudit::class);
        // Intent measured against capability across the whole resource registry — the standing half of
        // `splicewire:beam:particle:resources` (otb-ui-frontier-sidebar DESIGN-02). Registry-side like the
        // one above it, and in the MANIFEST rather than hardcoded in `BeamDoctorCommand` because the
        // manifest is what `surgeon:audit` discovers through the host's `ConformanceManifest` port; a
        // disagreement that only appears when an operator runs a command is a reading nobody is
        // accountable to. Advisory permanently — see the audit's docblock.
        $manifest->register('splicewire/laravel-beam', ParticleCapabilityDisagreementAudit::class);
        // Joins the PUBLISHED migration files this host will actually run (stamped filename → tables
        // created / pointed at) against each other, so a migration whose foreign key targets a table
        // created later is caught at boot rather than by a failed greenfield migrate. Reads published
        // files rather than package stubs because both facts it needs — the stamp and the resolved
        // table name — only exist after publish; see the class docblock for what that trade cost.
        $manifest->register('splicewire/laravel-beam', MigrationOrderingAudit::class);
        // browser-journeys 11: the doctor's catalog join — classifies every declared flow against this
        // host's gates and BEAM.md Deviations, and checks each Deviation key back against the catalog.
        // It GATES: a live flow pointing at an entry route the host never registered, or a BEAM.md key
        // no installed package declares, is a catalog↔host disagreement with a host remedy. Everything
        // host-dependent (a structurally-absent flow, a deviated one correctly off, a gate that threw)
        // is a note or a WARN, never fatal — see the audit's docblock. Registry-side, so it reads the
        // live catalog this host composed, and in the manifest like beam-core's newer audits.
        $manifest->register('splicewire/laravel-beam', FlowDoctorAudit::class, gate: true);

        // browser-journeys 13: the installed-package browser-suite mount. It GATES because a vendored
        // `tests/Browser` suite that no phpunit.xml testsuite collects — or a mounted directory with no
        // test files — reports a green run while proving none of that suite, the exact silent success this
        // mechanism exists to catch. Everything host-dependent stays a NOTE: a host that cannot run Pest
        // browser tests at all (no Pest 4 / no plugin), or one where ticket 12's package suites simply are
        // not installed yet, is inconclusive, never a failure (13 does not block on 12). Static and
        // never-throws — it reads composer + phpunit + the vendor file tree, booting no Pest class (F12).
        $manifest->register('splicewire/laravel-beam', BrowserSuiteMountAudit::class, gate: true);

        // Surgeon side — the three position-sensitive shapes, which need the AST. A host that composes beam
        // without `rushing/laravel-surgeon` autoloads nothing here and pays nothing; SurgeonWiringAudit
        // already instruments that case, so the silence is reported rather than mysterious.
        if (! interface_exists(SuggestsOperations::class)) {
            return;
        }

        $this->app->bind(ParticleWriteBypassAudit::class, fn ($app) => new ParticleWriteBypassAudit(
            $app->make(FacadeConformanceScope::class),
        ));
        $this->app->bind(ComposedTableConfigAudit::class, fn ($app) => new ComposedTableConfigAudit(
            $app->make(FacadeConformanceScope::class),
        ));
        $this->app->bind(TablePrefixBypassAudit::class, fn ($app) => new TablePrefixBypassAudit(
            $app->make(FacadeConformanceScope::class),
        ));
        // api-surface-coherence 131: a host class that declares its own `ResponseBody`, a subclass that
        // re-declares a role-rule member under the wrong keyword, or a `toResponse()` that builds its
        // JsonResponse outside `jsonResponseThatCannotThrow()`. Same scope as the three above — the
        // host's own source plus the family packages it composes through the overlay — and advisory for
        // the same reason: whether a host still carries a copy is a fact about the host. An operation
        // RETURNING the envelope is legal (beam-facade 194) and is never a row: the lint reads
        // declarations, not call sites. Registered on the manifest only, never on the command's own
        // list, so `splicewire:beam:doctor` and `surgeon:audit` each render it once (143's lesson).
        $this->app->bind(EnvelopeCopyAudit::class, fn ($app) => new EnvelopeCopyAudit(
            $app->make(FacadeConformanceScope::class),
        ));

        $manifest->register('splicewire/laravel-beam', ParticleWriteBypassAudit::class);
        $manifest->register('splicewire/laravel-beam', ComposedTableConfigAudit::class);
        $manifest->register('splicewire/laravel-beam', TablePrefixBypassAudit::class);
        $manifest->register('splicewire/laravel-beam', EnvelopeCopyAudit::class);
    }

    /**
     * Surgeon's conformance-sweep discovery port (ticket 07, decision 5) — generalized to a
     * zero-config beam default (beam-surgeon-rollout #01). A host used to hand-write this exact
     * binding in its own AppServiceProvider (splicewire-app did, before migrating onto this
     * default in #02); now any host that installs `rushing/laravel-surgeon` gets `surgeon:audit`
     * discovery of beam's registered audits for free. Guarded exactly like `registerSurgeonAudits()`
     * — a host without surgeon installed pays nothing and gets no binding.
     */
    protected function registerConformanceManifest(): void
    {
        if (! interface_exists(ConformanceManifest::class)) {
            return;
        }

        $this->app->bind(
            ConformanceManifest::class,
            fn ($app) => new CallbackConformanceManifest(
                fn () => $app->make(BeamDoctorManifest::class)->registrations(),
            ),
        );
    }

    /**
     * The estate-POLICY surgeon audits beam owns (ADR-0092 direction: beam depends DOWN on surgeon, the
     * foundation byte-splice engine). Each nominates a generic surgeon operation via the
     * Finding→Operation bridge (`Rushing\Surgeon\Operation\SuggestsOperations`) and self-registers into
     * {@see BeamDoctorManifest} so surgeon's conformance sweep (`surgeon:audit`) discovers them through
     * the host's `ConformanceManifest` port — exactly like any other consumer audit.
     *
     * Guarded on surgeon actually being installed (it is a dev-only dependency): a host that composes
     * beam WITHOUT rushing/laravel-surgeon autoloads nothing here and pays nothing — beam degrades
     * gracefully, mirroring the host provider's `interface_exists(ConformanceManifest::class)` guard.
     */
    protected function registerSurgeonAudits(): void
    {
        if (! interface_exists(SuggestsOperations::class)) {
            return;
        }

        // Bind each audit with its default host-scoped construction so the manifest can resolve it by
        // class-string (the sweep does `$app->make($audit)`): the house-style scan defaults to the app
        // base path; the SDK-drift audit points at the co-dev splicewire/laravel-connector checkout; the docblock
        // tier-audit scans the app base path and places FQNs via the surgeon PackageGraph.
        // House-style scans the app base path PLUS every package-contributed scan pair — a contributed
        // controllers/routes dir is family-owned source and rides the same forbidden-construct sweep.
        $this->app->bind(HouseStyleAudit::class, fn ($app) => new HouseStyleAudit(array_values(array_unique([
            $app->basePath(),
            ...$app->make(AuditScanPaths::class)->controllersDirs(),
            ...$app->make(AuditScanPaths::class)->routesDirs(),
        ]))));
        $this->app->bind(SdkEndpointDriftAudit::class, fn () => SdkEndpointDriftAudit::forClientPackage());
        $this->app->bind(ParticleControllerRedundancyAudit::class, fn () => ParticleControllerRedundancyAudit::forRoutes());
        $this->app->bind(ParticleOperationBypassAudit::class, fn () => ParticleOperationBypassAudit::forRoutes());
        // The bare-mount census scans `routes/` AND `app/` — half the estate's `Route::particle*()` call
        // sites are in a service provider, not a route file (api-surface-coherence 93).
        $this->app->bind(BareParticleMountAudit::class, fn () => BareParticleMountAudit::forRoutes());
        // The write-map burn-down reads the two DECLARATION registries rather than scanning source — the
        // slot it audits is a registered value, not a syntactic one, so there is nothing for a parser to do.
        $this->app->bind(UndeclaredWriteMapAudit::class, fn ($app) => new UndeclaredWriteMapAudit(
            $app->make(ParticleResourceRegistry::class),
            $app->make(ParticleOperationRegistry::class),
        ));
        // The wire-name burn-down reads particle declaration registries plus non-particle controller
        // method attributes (`RequestFromData`, `ResponseFromData`, `StreamsFromData`). Sibling of the
        // write-map meter — that one asks whether a DTO declared how it maps onto COLUMNS, this one asks
        // whether it declared what a client must SEND or receives, which is the published half.
        // api-surface-coherence 100. The host's OWN mapper config is passed in; identity mappings remain
        // quiet, while a configured mapper that rewrites a property name makes the contract host-owned.
        $this->app->bind(WireNameDeclarationAudit::class, fn ($app) => WireNameDeclarationAudit::forRegistries(
            $app->make(ParticleResourceRegistry::class),
            $app->make(ParticleOperationRegistry::class),
            input: config('data.name_mapping_strategy.input'),
            output: config('data.name_mapping_strategy.output'),
            router: $app->make(Router::class),
        ));
        $this->app->bind(DocblockTierAudit::class, function ($app) {
            $root = $app->basePath();
            // ⚠️ The vendor path is LOAD-BEARING, and omitting it made this audit structurally silent.
            // `PackageGraph::fromRoots()` ingests `vendor/<vendor>/<pkg>/composer.json` only when given a
            // vendor path; with one root and no vendor path the PSR-4 map holds exactly the app's own
            // prefix, so `packageForFqn()` returns null for every family FQN and the app's own FQN for
            // `App\…`. `isUpward()` needs a non-null target that differs from the own package — false for
            // BOTH cases, hence false for every reference in every file, by construction.
            // Measured 2026-08-31 at ~/Herd/splicewire-app: `packageForFqn('Splicewire\Beam\Facades\Beam')`
            // was NULL, and the audit had never emitted a finding at any host across ~2,057 scanned files.
            $graph = PackageGraph::fromRoots([$root], $root.'/vendor');

            return new DocblockTierAudit($this->phpFilesUnder($root), $graph->packageForRoot($root) ?? 'app', $graph);
        });
        $this->app->singleton(SdkHookMigrationBridge::class, fn () => new SdkHookMigrationBridge(
            script: config('beam.client.surgeon.sdk_hook_migration.bridge.script'),
            node: (string) config('beam.client.surgeon.sdk_hook_migration.bridge.node', 'node'),
            timeout: (int) config('beam.client.surgeon.sdk_hook_migration.bridge.timeout', 60),
        ));
        $this->app->bind(SdkHookMigrationAudit::class, fn ($app) => SdkHookMigrationAudit::forApp($app->make(SdkHookMigrationBridge::class)));
        $this->app->bind(SdkReturnsCoverageAudit::class, fn () => SdkReturnsCoverageAudit::forApp());
        $this->app->bind(SdkReturnsHandlerAgreementAudit::class, fn () => SdkReturnsHandlerAgreementAudit::forApp());
        $this->app->bind(SdkReturnsTypeScriptResolutionAudit::class, fn () => SdkReturnsTypeScriptResolutionAudit::forApp());
        $this->app->bind(TypeScriptShortNameCollisionAudit::class, fn () => TypeScriptShortNameCollisionAudit::forApp());
        $this->app->bind(StatusChannelLiteralDriftAudit::class, fn () => StatusChannelLiteralDriftAudit::forApp());
        $this->app->bind(TypeScriptUnknownResolutionAudit::class, fn () => TypeScriptUnknownResolutionAudit::forApp());
        // The negative-space detector reads the two particle registries and the LIVE route table.
        // ~~no host-scoped file paths, so it needs no `forApp()` seam of its own~~ — it takes one now
        // (beam-facade ticket 140). Its ARTIFACT is committed, and a committed artifact cannot carry
        // absolute per-machine paths, nor a count that moves with whether dev dependencies are installed.
        // Both answers come from the host's own `vendor/composer/installed.json`, which is host-scoped by
        // definition; see {@see PackageOrigin} for why composer's manifest and not the path shape.
        $this->app->bind(UndeclaredSurfaceAudit::class, fn ($app) => new UndeclaredSurfaceAudit(
            $app->make(ParticleResourceRegistry::class),
            $app->make(ParticleOperationRegistry::class),
            origins: PackageOrigin::forBasePath($app->basePath()),
        ));
        // The surface-posture projector and the document/runtime composer (soc2-readiness-dogfood 03).
        // The projector CONSUMES the negative-space audit above rather than re-walking the route table:
        // the exemptions, the tiering, and the closure handling are decisions already made there, and a
        // second copy would drift from them. Both are plain services — a mechanism, not a particle.
        $this->app->bind(RuntimeCorroborator::class, fn ($app) => new RuntimeCorroborator(
            $app->make(Router::class),
            $app->make(ParticleResourceRegistry::class),
            $app->make(ParticleOperationRegistry::class),
            $app->make(UndeclaredSurfaceAudit::class),
            (array) config('beam.surface.middleware_signals', []),
        ));
        // The Inertia leg of the same detector. Unlike the HTTP leg above it IS host-scoped and
        // filesystem-bound — `Inertia::render` props live in host source, not in any registry or route table —
        // which is exactly why it is a sibling audit rather than a row-producer inside that one.
        $this->app->bind(InertiaPropShapeAudit::class, fn () => InertiaPropShapeAudit::forApp());
        // The central-pin census scans the host's own code AND the family packages it composes — almost
        // every pin in the estate lives in a package, so an `app/`-only scan would report a comfortable zero
        // from inside every host while the backlog sat one directory over. See the audit's `forApp()`.
        $this->app->bind(CentralPinJustificationAudit::class, fn () => CentralPinJustificationAudit::forApp());
        // The resolvability sibling shares that census exactly — same scope, same rows — so a pin can never
        // appear in one audit's population and not the other's. See the audit on why it is a sibling.
        $this->app->bind(CentralPinResolvabilityAudit::class, fn ($app) => CentralPinResolvabilityAudit::forApp(
            $app->make(CentralPinJustificationAudit::class),
        ));
        // The third audit over that one census. Justification asks whether a pin is EARNED, resolvability
        // whether its connection EXISTS, and this one whether the pin changes which physical relation is
        // touched — `to_regclass()` under the pinned frame against every tenant frame. Same rows in all
        // three, so a pin cannot be visible to one and invisible to another.
        $this->app->bind(CentralPinRelationIdentityAudit::class, fn ($app) => CentralPinRelationIdentityAudit::forApp(
            $app->make(CentralPinJustificationAudit::class),
        ));
        // The one audit in the estate that compares a declaration against its OWN docblock rather than
        // against another declaration across a seam. Its TypeScript roots are DERIVED from the resolved
        // PHP roots (each package's structural JS sibling) plus whatever the host declares, so nothing
        // per-machine is committed anywhere.
        $this->app->bind(DeclarationDocblockAudit::class, fn () => DeclarationDocblockAudit::forApp());
        // attention-surfaces 16: the closed-vocabulary audit — a sibling that reads the LiteralTypeScriptType ARGUMENT the docblock audit never looks at. Same host-scoped roots.
        $this->app->bind(ClosedVocabularyAudit::class, fn () => ClosedVocabularyAudit::forApp());
        // Reads the resource registry — membership is a registered value, not a syntactic one, so there
        // is nothing for a parser to do and no host path to scope. Its skip branch is what keeps it
        // quiet in the 19 of 20 bootable Herd roots that declare no realms at all. The database manager
        // is for its second fact (api-surface-coherence 139): whether each model-backed registration's
        // table exists anywhere this host can see, which no declaration can answer.
        $this->app->bind(UnrealmedResourceAudit::class, fn ($app) => new UnrealmedResourceAudit(
            $app->make(ParticleResourceRegistry::class),
            $app->make('db'),
        ));
        // The realm registry's sibling meter, and deliberately a `bind` rather than a `singleton`: the
        // registry it holds is the boot singleton, but the audit itself must re-read `all()` on every
        // run so a realm contributed after beam's own boot clears its gate's finding.
        $this->app->bind(RealmGateCoverageAudit::class, fn ($app) => new RealmGateCoverageAudit(
            $app->make(RealmRegistry::class),
        ));
        // Reads the assembled route table and nothing else — no host path to scope, no registry to
        // consult, because a route name is only a defect in the company of the whole table. A plain
        // `bind` for the same reason `ResourceMountMap` is one: this is a READ over the live router, and
        // memoising it would hand a run the table as it stood at first resolve.
        $this->app->bind(DuplicateRouteNameAudit::class, fn ($app) => new DuplicateRouteNameAudit(
            $app->make(Router::class),
        ));
        $manifest = $this->app->make(BeamDoctorManifest::class);
        $manifest->register('splicewire/laravel-beam', HouseStyleAudit::class);
        $manifest->register('splicewire/laravel-beam', SdkEndpointDriftAudit::class);
        $manifest->register('splicewire/laravel-beam', ParticleControllerRedundancyAudit::class);
        $manifest->register('splicewire/laravel-beam', ParticleOperationBypassAudit::class);
        $manifest->register('splicewire/laravel-beam', BareParticleMountAudit::class);
        // Advisory, and it is the burn-down meter that decides when the duck-typed `toModelAttributes()`
        // branch and the snake-case fallback may be deleted (particle-write-surface 03). Not a gate: the
        // fallback it reports is still a supported path, so failing a build over it would be beam gating
        // beam's own documented behaviour — and the POPULATION is a host fact (which resources are
        // registered here) even though each row's verdict is a fact about the declaration.
        $manifest->register('splicewire/laravel-beam', UndeclaredWriteMapAudit::class);
        // Advisory, permanently. The POPULATION is a host fact (which Data classes this host declares),
        // and by the estate's rule a check whose answer depends on the host must not throw. Measured
        // 2026-08-28 on laravel-beam-calendars: fifteen Data classes declared NEITHER mapping axis, so
        // the package emitted `calendar_id` and demanded `calendarId` for the same field — read one key,
        // write another — and nothing anywhere reported it.
        $manifest->register('splicewire/laravel-beam', WireNameDeclarationAudit::class);
        $manifest->register('splicewire/laravel-beam', DocblockTierAudit::class);
        $manifest->register('splicewire/laravel-beam', SdkHookMigrationAudit::class);
        $manifest->register('splicewire/laravel-beam', SdkReturnsCoverageAudit::class);
        $manifest->register('splicewire/laravel-beam', SdkReturnsHandlerAgreementAudit::class);
        $manifest->register('splicewire/laravel-beam', SdkReturnsTypeScriptResolutionAudit::class);
        $manifest->register('splicewire/laravel-beam', TypeScriptShortNameCollisionAudit::class);
        $manifest->register('splicewire/laravel-beam', StatusChannelLiteralDriftAudit::class);
        $manifest->register('splicewire/laravel-beam', TypeScriptUnknownResolutionAudit::class);
        // Advisory: the estate's undeclared surface is a burn-down, and a several-hundred-endpoint backlog
        // that fails the build is just a blocked build. It ratchets via its committed artifact, not the gate.
        $manifest->register('splicewire/laravel-beam', UndeclaredSurfaceAudit::class);
        // Advisory, matching both other legs of the detector for the same reason: converting an inline prop
        // array into a declared page-props Data object is an API-contract commitment on the client boundary,
        // so it is a burn-down work-list, not a gate.
        $manifest->register('splicewire/laravel-beam', InertiaPropShapeAudit::class);
        // Advisory, permanently: 10 of the estate's 23 central pins cite nothing and 7 are clearly not floor,
        // so the output is a DOCUMENTATION backlog. A documentation backlog that fails the build is just a
        // blocked build. Reporting a pin is also not a claim it is wrong — the Role/Permission contradiction
        // it surfaces is ADR-sized and deliberately unresolved here.
        $manifest->register('splicewire/laravel-beam', CentralPinJustificationAudit::class);
        // Advisory, and NOT because the finding is soft — every finding it emits is a `fail`, because an
        // unresolvable pin is a guaranteed runtime fatal with no judgement in it. It is advisory because
        // "does connection [central] exist HERE" is a fact about the HOST, which
        // `rushing/laravel-doctor/docs/agents/gate-or-advisory.convention.md` names as its textbook advisory
        // case, and because ticket 88 ruled a foundation package may not decide what fails a root's build.
        // A host that wants it to gate registers this class in its own manifest with `gate: true`.
        $manifest->register('splicewire/laravel-beam', CentralPinResolvabilityAudit::class);
        // Advisory, permanently, and `warn` is its ceiling at every verdict. Whether a relation resolves —
        // and to WHICH pg_class OID — is a fact about the host's database at this instant, which is
        // `gate-or-advisory.convention.md`'s textbook advisory case and the exact shape that took
        // `~/Herd/tower` off the air when it was got backwards. It is also a snapshot rather than a
        // property of the code: a convergent pin becomes divergent the moment a tenant migration lands.
        // Nothing it reports is a claim that a pin is unnecessary, wrong, or removable.
        $manifest->register('splicewire/laravel-beam', CentralPinRelationIdentityAudit::class);
        // Advisory, and the split inside it is the point: `docblock.phantom-parameter` is a Fail, because
        // whether a docblock names a parameter the constructor beneath it declares is grammar its own
        // author could have gotten right without knowing which host would load it. The other two are Warns,
        // because both need a counterpart artifact whose PRESENCE is a fact about where the audit is
        // standing. The registration is advisory because the POPULATION — which packages this host composes
        // — is a host fact either way, and a foundation package does not decide what fails a root's build.
        $manifest->register('splicewire/laravel-beam', DeclarationDocblockAudit::class);
        $manifest->register('splicewire/laravel-beam', ClosedVocabularyAudit::class);
        // Advisory: every Eloquent model a family package ships should have its alias registered by that
        // package's OWN provider, not by the host composing it. Not a gate, and for the same reason the
        // others here are not — the scope is every model in every installed family package, which includes
        // many legitimately never used polymorphically (a pivot, a lookup table, timeline's Clip/Track).
        // A gate over that set blocks every host on day one and gets switched off within the hour. The
        // burn-down is one `Relation::morphMap()` line per finding.
        //
        // ⚠️ Advisory PERMANENTLY per ADR-0118 decision 6 — the "promote to `gate: true` once clear" note
        // that stood here is withdrawn. `gate: true` changes only an exit code, and every finding here is
        // `warn()` against a default `fail` floor, so the flip is inert; at `--floor=warn` it hard-fails
        // every host on 92 findings. Decision 6 moved enforcement's HOME to this audit, not its severity.
        // A host wanting it to block registers it in its own manifest with `gate: true` + `--floor=warn`.
        $manifest->register('splicewire/laravel-beam', MorphAliasCoverageAudit::class);
        // The other half of the same question, and the reason one audit could not do it. Coverage asks
        // "does this model have an alias" and reports it PRESENT — which it is. It has no view of whether
        // any writer asks for it. Measured 2026-09-01: `tenant_sync_lineages.syncable_type` held 5,871
        // rows of fully-qualified class names while coverage reported those models correctly aliased,
        // because one writer hand-assembled the row and six readers queried by `::class`.
        //
        // Advisory for the same reason as its sibling: the population is `installed.json` plus the host's
        // own `app/`, i.e. what THIS host composes, which is a host fact and never a throw.
        $manifest->register('splicewire/laravel-beam', MorphTokenBypassAudit::class);
        // The coverage question one axis over, and the one NOTHING here could ask: not "does this
        // model's alias exist" but "does this model have a declared surface at all".
        // `UndeclaredSurfaceAudit` computes from the live route table, and a model with no
        // `#[ParticleResource]` has no route — so it never enters the table, never reaches that
        // audit's committed artifact, and the ratchet over it is silent. The gap bites an ADOPTING
        // host hardest: N models, zero resources, and nothing saying where it stands.
        //
        // Advisory, and unlike its siblings this one could not be a gate even in principle: "every
        // model should have a resource" is FALSE as stated — a pivot, a lookup table, an aggregate's
        // private detail all legitimately have none. Same population argument ADR-0118 decision 6
        // settled permanently for MorphAliasCoverageAudit above, plus the host-fact rule: whether a
        // model is surfaced HERE is not something a declaration's author could have gotten right
        // host-blind, and a check of that shape that threw at boot took `~/Herd/tower` off the air.
        // So: no `gate: true`, no `--check`, no CI-failing path. A host wanting it to block registers
        // it in its OWN manifest with `gate: true` and runs `--floor=warn`; a host wanting it quieter
        // names models in `beam.core.surgeon.model_surface_coverage.exclude_models`.
        $manifest->register('splicewire/laravel-beam', ModelSurfaceCoverageAudit::class);
        // Advisory, permanently. The explicit `beam.core.resources.classes` / `frame.resources` list is
        // registered FIRST — before beam's own manifest/scan and before every other package's provider
        // boots — so under `OnKeyDuplicate::Supersede` a host's listed override is the entry that LOSES,
        // silently, while the provider-boot route the registry's own docblock describes wins
        // (registry-kernel ticket 67). The population is a host fact — which classes this host lists and
        // which packages it composes them with — so by the estate's rule this reports rather than throws,
        // and the ordering is left exactly as ticket 19 D1 settled it.
        $manifest->register('splicewire/laravel-beam', ListedResourceDisplacementAudit::class);
        // Advisory, permanently — and the WIDER population the audit above measures a slice of. That one
        // reads the explicit config list (7 roots, 31 entries); this one reads the registry itself, so it
        // sees every displacement however it arrived — attribute scan, package provider, host provider,
        // config list. Measured at the booted `~/Herd/splicewire-app` 2026-08-31: 21 of 53 resource keys
        // and 10 of 36 operation keys carry a displaced entry that no instrument had ever read, against
        // ONE resource key and zero operations at `~/Herd/tower`. Which packages a host composes, and in
        // what provider order, is the definition of a host fact, so this reports and never throws.
        $manifest->register('splicewire/laravel-beam', SupersededDeclarationAudit::class);
        // Advisory, permanently — and it is the reason `beam.core.http.envelope` is a config key rather
        // than the container bind it replaced (particle-manifest-repatriation ticket 04). A bind has no
        // declaration site any instrument can read, so "which wire shape does this host answer" could
        // only be learned by booting the host and resolving the port; measured that way across
        // `~/Herd/*`, exactly one host bound it and two hosts served divergent contracts off the same
        // routes with nothing able to say so. Which envelope a host SHOULD serve is a host fact — beam's
        // neutral default is right for a headless host and wrong for a tower-backed one — so this
        // reports the resolved shape and only warns on the misconfigurations.
        $manifest->register('splicewire/laravel-beam', ResponseEnvelopeAudit::class);
        // Advisory, permanently, and NOT as a burn-down posture that could later be promoted: whether a
        // resource is realmed is a fact about the HOST, and the same declaration is unrealmed at
        // `~/Herd/splicewire-app` and UNREALMABLE at `~/Herd/tower`, which declares no realms to join.
        // Swept 2026-08-30: the flagship is the only one of the 20 bootable Herd roots that declares
        // `frame.realms` at all, so a gate here would fail every other host on a configuration they
        // deliberately do not use. That is the shape of the event-catalog outage — true at the flagship,
        // false at tower, and tower could not boot until it was downgraded. A host that wants it to gate
        // registers this class in its own manifest with `gate: true`.
        $manifest->register('splicewire/laravel-beam', UnrealmedResourceAudit::class);
        // Advisory, non-negotiably, and for the sharper half of the same reason as the audit above:
        // whether a realm is REGISTERED is a fact about which capability packages a host composes and
        // when their providers boot, so a host may legitimately register a realm after config is loaded
        // and a throw here would assert load order as correctness. That is exactly the shape that took
        // `~/Herd/tower` off the air. Swept 2026-08-30: four of the sixteen beam-installing Herd roots
        // declare realm gates at all (audiostud gates operator+tenant; the beam/satellite/tower starters
        // gate operator), twelve declare none including the flagship, and ZERO orphans remain — the three
        // starters' `os` gates, against a realm RealmRegistry has never shipped, were deleted hours
        // earlier. A zero reading is the argument for the instrument, not against it.
        $manifest->register('splicewire/laravel-beam', RealmGateCoverageAudit::class);
        // Advisory, and this is the one registration here where "advisory" understates the finding rather
        // than overstating it: a duplicate route name makes `route:cache` throw, so a host carrying one
        // cannot deploy a cached table at all. It is still not a gate, because which routes are assembled
        // is the definitive fact about the HOST — the same beam mount collides at `~/Herd/audiostud`
        // (an Inertia page route and a particle listing both claiming `songs.index`) and not at the
        // flagship, and neither package could have known. Measured 2026-08-30: the flagship's 883 named
        // routes collide zero times and cache cleanly, while audiostud, prahsys-gateway (80) and
        // prognosix-api (2) all fail `route:cache` outright. A gate would fail those roots on day one
        // over route files beam does not own. A host that wants it to gate registers this class in its
        // own manifest with `gate: true` — and given the deploy consequence, most should.
        $manifest->register('splicewire/laravel-beam', DuplicateRouteNameAudit::class);
    }

    /**
     * The registry-conformance regime (registry-kernel ticket 35, from ticket 14) — three audits and one
     * ratchet command, all **doctor-side and unconditional**.
     *
     * ## Unconditional is the fix, not a detail
     *
     * {@see UndescribedRegistryAudit} was registered in {@see registerSurgeonAudits()} until now, which put
     * the estate's only GATE behind `interface_exists(SuggestsOperations::class)` — and
     * `rushing/laravel-surgeon` is a `require-dev` of beam. So the one check the effort was willing to block
     * on was silently absent from every production host: enforcement as a function of host composition,
     * which is ticket 04 D1's defect wearing a different hat, and the reason ticket 14 D7 moved it here.
     * The two ticket-35 audits are registered beside it for the same reason rather than for a different one.
     *
     * They pay the price that goes with it. `nikic/php-parser` arrives through surgeon, so an unconditional
     * audit can run in a host without it — and both of the shape-reading audits report their own blindness
     * there instead of an empty work-list. See {@see UndescribedRegistryAudit::detectionAvailable()}.
     *
     * ## Gates and advisories, and the line between them
     *
     * ⚠️ This heading read *"One gate, two advisories"* and undercounted: two of the three register
     * `gate: true`. Registry-kernel 76 moved the line rather than the count — {@see UndescribedRegistryAudit}
     * still gates, but only over classes that `implements Registry` and omit the attribute; its shape
     * heuristic's suspicions now report at Warn. The invariant both gates share is the one below: a gating
     * population must be one that answered the question in its own source.
     *
     * {@see RegistryConformanceAudit} gates because its population OPTED IN by declaring `#[IsRegistry]`, so
     * it carries no suppression list of any kind (14 D6). That property only holds because
     * {@see UndeclaredRegistryShapeAudit} exists beside it to carry every judgement call — which is exactly
     * why the second one never gates. Splitting them was ticket 14's central decision; registering them
     * apart is what makes the split real rather than documentary.
     */
    protected function registerRegistryConformanceAudits(): void
    {
        // The meta-audit reads the LIVE index to derive its own scan scope, so it is bound off the container
        // rather than given a static path list — the governed set is whatever has described itself by boot.
        $this->app->bind(UndescribedRegistryAudit::class, fn ($app) => UndescribedRegistryAudit::forIndex(
            $app->make(RegistryIndex::class),
        ));

        // The gate reads the live container binding table plus the index, so its claim is about THIS
        // composition and never about the family (14 D2, D12).
        $this->app->bind(RegistryConformanceAudit::class, fn ($app) => new RegistryConformanceAudit(
            $app,
            $app->make(RegistryIndex::class),
        ));

        // The advisory report consumes the meta-audit's structural test at HOST scope — same verbs, same
        // exclusions, one implementation, a wider net. A second copy of that heuristic would drift.
        $this->app->bind(UndeclaredRegistryShapeAudit::class, fn ($app) => new UndeclaredRegistryShapeAudit(
            UndescribedRegistryAudit::forHost($app->make(RegistryIndex::class)),
            (string) (config('beam.core.registry_conformance.artifact') ?? base_path('.beam/registry-conformance.json')),
            UndeclaredRegistryShapeAudit::DEFAULT_WHITELIST,
            TrackerTicketStatus::fromConfig(),
        ));

        $manifest = $this->app->make(BeamDoctorManifest::class);

        // GATE, over HALF of what it scans — and the half is the whole point (registry-kernel 76).
        //
        // This comment used to argue that blocking was proportionate because the population "opted in by
        // declaring". ⚠️ That justification had already broken when it was written. The audit's reach is
        // `governedRoots()` — one directory per package that owns a root — so a class is judged because a
        // SIBLING declared. Measured 2026-08-31: conforming one registry in `rushing/laravel-request-logs`
        // turned `RequestLogCollector` and `RequestLogTracker` into gate FAILs with no change to either
        // class, both of them carrying a measured `drop: not-a-registry` verdict. The property is monotone
        // the wrong way: every registry the estate conforms drags that package's remaining registry-shaped
        // siblings into a gate they never joined, so the FAIL count is a function of sweep progress rather
        // than of code quality.
        //
        // So the gate keeps only the certain question — `implements Registry` with no `#[IsRegistry]`, a
        // class contradicting itself in one file, which is grammar its author could have gotten right
        // without knowing the host and is therefore what this estate lets throw. The shape heuristic's
        // suspicions are re-channelled to Warn by the audit itself and dispositioned by
        // `UndeclaredRegistryShapeAudit` below — ticket 35 §4's division of labour, restored. Nothing is
        // whitelisted (57's refusal stands, `DEFAULT_WHITELIST` is still empty), no verb list is tuned, and
        // no finding is lost; only its channel changed.
        //
        // The gating population is small and is empty at both hosts measured, which is precisely when this
        // estate's signature defect fires — so the audit's PASS names what it covered and what it did not.
        $manifest->register('splicewire/laravel-beam', UndescribedRegistryAudit::class, gate: true);

        // GATE, and the second one the estate has ever had — see the audit's own docblock for why the usual
        // "blocks every host on day one" objection does not reach a population that opted in by declaring
        // itself. Its `implements Registry` check reports rather than blocks until tickets 37/38 land the
        // migration; that is one population-wide flag naming no rows, not a suppression list.
        $manifest->register('splicewire/laravel-beam', RegistryConformanceAudit::class, gate: true);

        // Advisory, permanently. This is where every judgement call about a registry-SHAPED class lives, and
        // a judgement call that fails the build is a judgement someone else made for you. It ratchets via
        // its committed artifact and `splicewire:beam:registry-conformance --check`, not via the gate.
        $manifest->register('splicewire/laravel-beam', UndeclaredRegistryShapeAudit::class);

        // Advisory, and it CANNOT be anything else: index membership is a composition fact, so the same
        // declaration is a finding at a host that does not install its owning package and correct at one
        // that does. Registry-kernel 73 step 1 — the check for the hole that produced that ticket, where
        // five beam registries declared, conformed, and sat outside the index for three days while five
        // instruments read green over them because every one of them was asking the DECLARATION question.
        // Host-scoped rather than ratcheted onto index membership: a package whose registries all missed
        // the index is exactly what this looks for, and the ratchet would scope it out.
        $this->app->bind(UnindexedRegistryAudit::class, fn ($app) => UnindexedRegistryAudit::forHost(
            $app->make(RegistryIndex::class),
        ));

        $manifest->register('splicewire/laravel-beam', UnindexedRegistryAudit::class);
    }

    /**
     * Absolute paths of every `.php` file under a root (skipping `vendor`/`node_modules`/`.git`) — the
     * file set {@see DocblockTierAudit} scans. Mirrors the moved `surgeon:docblock` command's own walk.
     *
     * @return list<string>
     */
    protected function phpFilesUnder(string $root): array
    {
        if (! is_dir($root)) {
            return [];
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                static function (\SplFileInfo $current): bool {
                    if ($current->isDir()) {
                        return ! in_array($current->getFilename(), ['vendor', 'node_modules', '.git'], true);
                    }

                    return $current->getExtension() === 'php';
                },
            ),
        );

        $files = [];
        foreach ($iterator as $entry) {
            /** @var \SplFileInfo $entry */
            if ($entry->isFile()) {
                $files[] = $entry->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    public function packageBooted(): void
    {
        $this->bootConfigOverrides();

        // frame-foundation 93: beam's context contributors, registered under beam's own keys in frame's
        // `frame.context-contributors` registry, in this order (a later position wins a context two contributors
        // name; the resource's own declaration wins over all). Each factory resolves beam's scoped binding through
        // the CURRENT container when it is called and captures nothing at boot (decision 87, ruling 3).
        $contributors = $this->app->make(ContextContributorRegistry::class);
        $contributors->register('beam.contributions', static fn (): ResourceContextContributor => app(ContributionContextNodes::class), by: 'splicewire/laravel-beam');
        $contributors->register('beam.collections', static fn (): ResourceContextContributor => app(CollectionResourceContextNodes::class), by: 'splicewire/laravel-beam');

        // localization 09: a property's title and description resolve through the ladder. Appended at boot, after every
        // provider has merged `data-schemas.strategies`, under the estate's in_array guard (the frame precedent).
        $strategies = (array) config('data-schemas.strategies', []);
        if (! in_array(TranslatedPropertyTextStrategy::class, $strategies, true)) {
            config(['data-schemas.strategies' => [...$strategies, TranslatedPropertyTextStrategy::class]]);
        }

        if (! $this->app->make(Gate::class)->has(Particle\Backing\ActorOwnedParticleAccess::WRITE)) {
            $this->app->make(Gate::class)->define(Particle\Backing\ActorOwnedParticleAccess::WRITE,
                [Particle\Backing\ActorOwnedParticleAccess::class, 'permits']);
        }

        // config-sections 05: the operator-tier ops on `beam-config` ask this ability, which asks the resource's own
        // declared policy ({@see ConfigSectionAccess::permits()}). A host that defines it first keeps its definition.
        if (! $this->app->make(Gate::class)->has(ConfigSectionAccess::OPERATE)) {
            $this->app->make(Gate::class)->define(ConfigSectionAccess::OPERATE,
                static fn (?Authenticatable $actor = null, mixed $subject = null): bool => ConfigSectionAccess::permits($actor));
        }

        // config-sections 07: `beam-config`'s declared read policy. The staff key outside a tenant (as 02 and 05 declared
        // it), the host's `beam.core.config_overrides.tenant_ability` inside one ({@see ConfigSectionAccess::allowsRead()}).
        if (! $this->app->make(Gate::class)->has(ConfigSectionAccess::READ)) {
            $this->app->make(Gate::class)->define(ConfigSectionAccess::READ,
                static fn (?Authenticatable $actor = null): bool => ConfigSectionAccess::allowsRead($actor));
        }

        // `Hook` binds its authorization HERE, in the package that owns the model, the way taxonomy binds
        // `Silo`/`Tag` and knowledge binds `Fragment` (the host's policy map stays empty on purpose). Until
        // this line existed the model carried NO policy, and the estate read that absence four ways at
        // once: `ResourceFiltersController` fell through (every `hooks/filters/*` read answered any
        // authenticated user), `GateWriteGate` denied every subjectless `POST /hooks` to everyone but
        // Root, `HookSubscriptionReach` 403'd every `hooks.*` subscription, and the Frame nav hid the
        // seat. One declaration, consumed by all four (api-surface-coherence 135; the `hook.*` family is
        // seeded to a host's admin role by the host — a member with no token is denied, which is the
        // cascade's own default).
        CascadePolicyRegistrar::register(Hook::class);

        // agreements 07 joins the web/api groups BEFORE localization, which keeps ResolveLocale last in each group (its
        // own tests pin that); execution order is the priority list's either way.
        $this->bootRouteRequirements();
        $this->bootLocalization();

        // `BeamSchema` — the same shape, one line later (api-surface-coherence 147). Its docblock had
        // promised a "policy seam (schemas may be permissioned)" since the model was promoted, and
        // nothing ever used it: `schemas` sat in 135's no-policy bucket with the four readers above
        // disagreeing about what that meant. The `beam-schema.*` family is a host's admin role's to
        // seed; the host's own `schemas.manage` verb (freeze/migrate) is a `Gate::define` the policy
        // leaves alone.
        // UX-08c: RESERVED, so its tokens reach a role only when the host grants them by name.
        $this->app->make(Gate::class)->policy(BeamSchema::class, BeamSchemaPolicy::class);

        // `GitRepo` — the last beam-owned model a starter's tenant realm lists with no read boundary at
        // all: no policy, no row predicate, no tenancy, and the tenant realm is ungated. Once 473fbfd
        // made `ResourceReadGuard` refuse such a read and 88f872fd3 made `ResourceVisibility::listable()`
        // ask that guard, the `git-repo` seat (a host's repo roots and dirty paths) vanished for every
        // member while it had been the ONLY seat an unprovisioned user was ever shown. It is declared
        // here, the same shape as the two above, so a team role's `git-repo.view` token (granted by
        // beam-accounts' `RolePermissions` from the Gate's policy map) is what reads it.
        // UX-08c: RESERVED, so its tokens reach a role only when the host grants them by name.
        $this->app->make(Gate::class)->policy(GitRepo::class, GitRepoPolicy::class);

        // Every route macro this package ships, contributed by the trait that OWNS it rather than
        // hand-listed here: the particle resource/op mounts, the `->beam()` route-metadata namespace,
        // and the rendering mount. Each link declares its own `order:`, so adding one is `use`-ing a
        // trait — and the sequence does not rest on where a `use` statement sits, which `pint`'s
        // `ordered_traits` fixer would resort alphabetically.
        $this->chainTraitMethods('boot');

        // SINGLE-TENANT shared-migrations fallback (beam-install-turnkey trap 1). Every beam-* package
        // publishes its ubiquitous tables into ONE destination, `database/migrations/shared/` — a SUBDIR
        // the stock framework migrator never recurses into. beam-tenancy's registerSharedMigrationsPath()
        // is the HOST-side half that runs it (central + tenant passes), but a SINGLE-TENANT host without
        // beam-tenancy would get those stubs published yet SILENTLY NOT migrated (`migrate` reports
        // "Nothing to migrate"). So when the tenancy package is ABSENT, beam-core itself registers the
        // shared directory for the central migrate pass — making even a host that never runs
        // `splicewire:beam:install` safe. GUARDED on the tenancy provider not being present so it NEVER
        // double-registers on a multi-tenant host (that package owns the path). `loadMigrationsFrom` over
        // an empty/missing directory is a harmless no-op, so this is safe before the first publish too.
        if (! $this->sharedMigrationsOwnedByTenancy()) {
            $this->loadMigrationsFrom(database_path('migrations/shared'));
        }

        // Base-tier readiness command. Moat-free (never touches the satellite); the
        // frame/intake-door/data-schemas checks it runs are advisory + presence-conditional.
        if ($this->app->runningInConsole()) {
            $this->commands([
                BeamDoctorCommand::class,
                // browser-journeys 13 (ticket 03 Q6): the read-only coverage gate. Reads a browser run's
                // JUnit and exits non-zero when any installed splicewire/* browser suite that ships tests
                // produced zero testcases — the Sweep's "did the mounted suites actually run?" check.
                BrowserCoverageCommand::class,
                BeamInstallCommand::class,
                // The install's convergence preflight, as a READ-ONLY entry point (beam-facade 146).
                // Registered beside the installer because it is the same phase asked without the mutation:
                // before this, "what would collide if I published?" could only be asked by an operator
                // willing to publish. It also reaches the population no migrator-tied instrument can —
                // unpublished package stubs — which is where ticket 108's evidence base lives.
                ConvergencePreflightCommand::class,
                BeamSeedCommand::class,
                FrameCacheCommand::class,
                FrameClearCommand::class,
                // The client-SDK codegen (promoted from the platform app) + its umbrella. Source-agnostic:
                // a host binds a RouteManifestSource per realm into `beam.client.sources`. The default
                // tenant binding is the particle-route source (below), so a fresh satellite generates from
                // its mounted `#[ParticleResource]` routes with no further wiring.
                GenerateClientSdkCommand::class,
                // The contribution registry's codegen half: an owner resource's read type intersected
                // with every contributed slice (particle-contribution-seam #22). Unconditional and inert
                // — a host with no contributions generates an artifact that declares nothing.
                GenerateContributedTypesCommand::class,
                // The same emit-or-fail guarantee, widened from contribution slices to the WHOLE declared
                // particle surface. Writes nothing — it is a check, and a check that changed what emits
                // would silently retype the frontend.
                VerifyDeclaredTypesCommand::class,
                GenerateAssetsCommand::class,
                UndeclaredSurfaceCommand::class,
                // The registry ratchet's write/check/json surface (registry-kernel ticket 35 §3). Sits
                // beside the undeclared-surface command it is modelled on, and unconditional for the same
                // reason its audits are: the artifact is the accountability, and a command that only exists
                // where a dev dependency does is a ratchet half the fleet cannot turn.
                RegistryConformanceCommand::class,
                // The particle scaffolders (particle-doctrine-convergence ticket 08). The estate had NO
                // generator of any kind, and that absence is the mechanical reason deviation propagates: an
                // agent adding a surface reverse-engineers the pattern from whatever example it opened and
                // inherits that example's deviations. These mint the shape slots ALREADY FILLED, so the
                // declaration exists before the logic does and a fresh surface is born conformance-clean.
                MakeParticleResourceCommand::class,
                MakeParticleOpCommand::class,
                // …and the scaffold-family additions (tickets 01/02): the relative + backing halves
                // of a resource, and the beam-workflows definition set — same chassis, same rule
                // (slots emitted filled, wiring printed off the emitted constants).
                MakeParticleRelativeCommand::class,
                MakeParticleBackingCommand::class,
                MakeWorkflowCommand::class,
                // …and the third declaration site's generator (make-surface 03): an Inertia page born with
                // `#[ResponseFromData]` on its action and a Data object at its render, same chassis.
                MakePageCommand::class,
                // The registry's own reading surface (otb-ui-frontier-sidebar DESIGN-02, reshaped from an
                // operator SCREEN to a command). Nav-invisibility is the registry's default — most
                // declarations name no `section` — so nothing in-product could enumerate the vocabulary;
                // and a screen over that set would have to reimplement the host's secure-by-omission nav
                // gate or disclose resources the viewer is denied. A shell already holds the host.
                ParticleResourcesCommand::class,
                // localization 07: every rung tried for a key, a locale and a realm, and the one that answered.
                LangRungsCommand::class,
                // localization 12: every key the host can emit, the keys a locale is missing, and the literal ratchet.
                LangKeysCommand::class,
                LangMissingCommand::class,
                LangRatchetCommand::class,
                // localization 16: the translation content fingerprint the client catalog memo keys on.
                Console\LangFingerprintCommand::class,
                // localization 46: the flag-free clear task optimize:clear runs (it calls each task as a command name).
                Console\LangFingerprintClearCommand::class,
                // Config Sections' committed JSON Schemas (ADR-0245): regeneration writes, `--check` only reads.
                ConfigSectionSchemasCommand::class,
                // config-sections 06: adopting the convention is one command; drift is reported, never overwritten.
                MakeConfigSectionCommand::class,
                // env-inventory 02: the package's grandfathered env names, which may only shrink; the audit only reads.
                EnvPrefixBaselineCommand::class,
                // browser-journeys 17: the `browser:` namespace's first command — promote the suite's fresh
                // captures into the COMMITTED screenshot baselines. The ONLY writer under
                // `tests/Browser/baselines` (browser-journeys 35); gated to the single designated record host (determinism
                // signature + the operator-set marker) so a stray run on an arch-twin cannot overwrite them.
                RecordBrowserBaselinesCommand::class,
            ]);

            // The estate-POLICY surgeon commands relocated DOWN from surgeon (they hard-code estate
            // opinions over surgeon's generic byte-splice mechanisms — the mechanism stays in surgeon,
            // policy + its runner move to beam): `surgeon:house-style` (the "no strict_types/final/readonly"
            // strip) and `surgeon:docblock` (the "no up-tier {@see}" tier-audit; it still imports the
            // surgeon-resident DocblockDerefOperation — the legal downward edge). Guarded on surgeon being
            // installed — the commands construct surgeon-resident classes, so a host without surgeon
            // simply doesn't get them.
            if (interface_exists(Operation::class)) {
                $this->commands([
                    HouseStyleCommand::class,
                    DocblockCommand::class,
                ]);
            }

            // Wire the manifest into Laravel's `optimize` / `optimize:clear` so it builds and clears
            // alongside the framework's own caches (the supported ServiceProvider hook).
            $this->optimizes(
                optimize: 'splicewire:beam:frame:cache',
                clear: 'splicewire:beam:frame:clear',
                key: 'beam-frame-resources',
            );

            // The particle scaffolders' stubs, publishable so a host can customize what its own surfaces are
            // born as. `ParticleGeneratorCommand::resolveStubPath()` prefers the host copy at the SAME
            // relative path, which is the framework's own `stub:publish` convention — publish once, edit in
            // place, every later generate picks it up with no flag. Deliberately NOT registered as a
            // `splicewire:beam:install` step: a host that never customizes its stubs should carry no copy of
            // them, and an unpublished stub is not a missing file, it is the default.
            $this->publishes([
                dirname(__DIR__).'/stubs' => base_path('stubs'),
            ], 'beam-stubs');

            // The client-runtime reference implementation (particle-doctrine-followups #12): the two
            // host-owned modules the generated client imports (`beam.client.{client_import,routes_import}`).
            // Published to the satellite alias root (`resources/js/lib`) — a platform-layout host copies
            // them under its own alias root instead. NOT an install step: `vendor:publish` never
            // overwrites an existing file, but a host that hand-rolled its runtime shouldn't gain a
            // second copy in a layout it doesn't use; `ClientRuntimeContractAudit` names this tag when
            // either module is missing. Contract: docs/client-runtime-contract.md.
            $this->publishes([
                dirname(__DIR__).'/stubs/client-runtime/api.ts' => resource_path('js/lib/api.ts'),
                dirname(__DIR__).'/stubs/client-runtime/routes.ts' => resource_path('js/lib/routes.ts'),
            ], 'beam-client-runtime');
        }

        // beam-core registers ITS OWN install step, core-first (order 0), like any consumer — the config
        // AND the publish-only substrate migrations. Consumers self-register their steps from their own
        // providers (ticket 08). The publish tags are package-tools' auto-generated group names, which
        // STRIP the `laravel-` prefix (Package::shortName() → `beam`): the config group is `beam-config`
        // and the migrations group is `beam-migrations` (NOT `laravel-beam-*`). `beam-migrations` publishes
        // the base-table stubs into the host, re-stamped to the install moment (flat → database/migrations/,
        // tenant/ → database/migrations/tenant/); `migrates: true` then runs a single `migrate` at the end
        // so the freshly-published copies apply.
        $this->app->make(BeamInstallManifest::class)->register(
            package: 'splicewire/laravel-beam',
            publishTags: ['beam-config', 'beam-migrations'],
            migrates: true,
            order: 0,
        );

        // beam-core is itself an "operator" of the estate-wide publish-only stub migrations convention
        // (BeamServiceProvider docblock above) — declares the doctor/operator check on ITS OWN
        // migrations, same as every other beam-* package declares it on theirs.
        $this->app->make(BeamDoctorManifest::class)->stubMigrations('splicewire/laravel-beam', self::class);

        // splicewire-ecosystem ticket 15: beam-core self-registers the fleet AGENTS.md/CLAUDE.md
        // convention drift check on EVERY host that installs it — a host repo never has to opt in.
        // Advisory (gate defaults to false): this is drift-checking, not a hard failure.
        $this->app->make(BeamDoctorManifest::class)->register(
            'splicewire/laravel-beam',
            AgentsMdConventionAudit::class,
        );

        // The fleet test-runner convention (docs/agents/test-runner.convention.md): family repos test on
        // Pest. Same self-registering, advisory shape as the AGENTS.md check above — a repo answers for
        // itself and nothing gates. Beam core is currently one of the thirteen holdouts, so this package
        // ships an audit it fails; that is the TablePrefixBypassAudit shape, not an oversight.
        $this->app->make(BeamDoctorManifest::class)->register(
            'splicewire/laravel-beam',
            TestRunnerConformanceAudit::class,
        );

        // Published copies of migrations beam has since RETIRED. Publishing is a copy, so a squash
        // upstream cannot reach back into a host — and a stale copy usually sorts EARLIER than the stub
        // that replaced it, creating the table in a shape the survivor then refuses to converge onto.
        // One such file produced 421 failures in tower's suite; the guard was right and the cause was
        // invisible. Advisory: the remedy deletes a file from the host's own database/migrations, which
        // is the host's call.
        $this->app->make(BeamDoctorManifest::class)->register(
            'splicewire/laravel-beam',
            RetiredMigrationAudit::class,
        );

        // beam-facade #110: the OTHER direction of the same defect — a ledger row whose migration file
        // the host cannot produce, because a publish was run and then never committed. RetiredMigration
        // reports a file that should not exist; this reports the absence of one that should. Measured at
        // rushing/audiostud: twelve orphan rows, two of which (`create_ranks_table`,
        // `create_rank_trees_table`) meant twelve RanksTest cases passed on the dev database and failed
        // on every fresh one. Advisory — the repair is re-publish-and-commit OR delete the row, and only
        // the host knows which.
        $this->app->make(BeamDoctorManifest::class)->register(
            'splicewire/laravel-beam',
            LedgerAheadOfRepositoryAudit::class,
        );

        // api-surface-coherence 143: a `#[ParticleResource(group: '…')]` word that resolves to no group
        // on this host. A host renamed its group (`compliance` → `determination`) and six package
        // declarations kept the old word for a day with nothing anywhere reporting it — rung 2 resolves
        // a loose word and answers a miss with null by design. Advisory: whether a word resolves is a
        // fact about the HOST's taxonomy, and package defaults a host never adopts are legitimate. It
        // reads the declared word, not the placement, so a rung-1 assignment cannot hide the row.
        $this->app->make(BeamDoctorManifest::class)->register(
            'splicewire/laravel-beam',
            OrphanedGroupWordAudit::class,
        );

        // localization 12: a key cannot ship quietly. Advisory, each stating the population it read (PHP-emitted keys
        // only until localization 16): a literal key that resolves nowhere, a realm line with no base, a derived-group
        // line no declaration derives, per-locale coverage, and a framed label that relies on English inflection.
        foreach ([
            LocalizationUnresolvedLiteralKeyAudit::class,
            LocalizationLangFileAudit::class,
            LocalizationCoverageAudit::class,
            // localization 16: the discovered client catalog's state, refused namespaces and admitted population.
            Doctor\LocalizationClientCatalogAudit::class,
            LocalizationEnglishDerivationAudit::class,
            // RULING-01's Downstream row for 12: unkeyable identities, double defaults, a column equal to its title, and
            // a namespace collision.
            LocalizationDeclarationAudit::class,
        ] as $audit) {
            $this->app->make(BeamDoctorManifest::class)->register('splicewire/laravel-beam', $audit);
        }

        // The OTHER half of the same declaration, and the defect that produced the NavSectionRegistry
        // seam: a `#[ParticleResource(section: '…')]` a package declares and NOTHING seats here, so the
        // resources attach to a section that does not exist and never render. Measured across the family
        // on 2026-09-05: 9 packages declared 30 sections and 11 of them named a section no host seated.
        // No instrument could see it — every existing check asks about the declaration, and this is a
        // question about the PAIR.
        //
        // Advisory, permanently. An unseated section is often the right outcome (the host chose not to
        // surface those rows), and the audit's own reach is partial: a section a host seats in a
        // hand-authored `Rushing\DataNav` tree is unreadable from beam, which does not depend on
        // data-nav — it reports as unseated and says so in its own finding text. That is a check whose
        // answer depends on the host, so it may never join an exit code.
        $this->app->make(BeamDoctorManifest::class)->register(
            'splicewire/laravel-beam',
            UnseatedNavSectionAudit::class,
        );

        // The attrition counter for the `->beam()->returns()` macro (particle-doctrine: it "deprecates
        // by attrition, not by a rename"). ADVISORY for a reason worth stating: a macro declaration is
        // CORRECT — it wins precedence and the generated client is typed off it — so this is migration
        // debt, never a contract hole. It is deliberately NOT folded into UndeclaredSurfaceAudit: that
        // audit's first legal declaration site IS the macro, and conflating the two is the exact defect
        // cf93e8c repaired, where every macro-declared route counted as undeclared.
        $this->app->make(BeamDoctorManifest::class)->register(
            'splicewire/laravel-beam',
            MacroDeclaredSurfaceAudit::class,
        );

        // beam-docs-satellite 65: a resource whose LIST read is gated by nothing — no predicate in its
        // base query, no policy on its model, no tenancy on its mount. `ParticleController::index()`
        // fails that read closed at REQUEST time (403); this audit tells a host which mounts would answer
        // so before a caller finds out, walking the booted resource registry
        // and a source grep cannot see it. Advisory, and never a boot-time refusal: tenancy on a mount and
        // a policy on a model are facts about the HOST. Reads the finished route table, so it is bound
        // lazily off the container.
        $this->app->bind(UngatedResourceReadAudit::class, fn () => UngatedResourceReadAudit::forApp());
        $this->app->make(BeamDoctorManifest::class)->register(
            'splicewire/laravel-beam',
            UngatedResourceReadAudit::class,
        );

        // Launch security row 51a71469: the ratchet on the list read's remaining open pass (a policy without viewAny).
        $this->app->bind(OpenListResourceAudit::class, fn () => OpenListResourceAudit::forApp());
        $this->app->make(BeamDoctorManifest::class)->register(
            'splicewire/laravel-beam',
            OpenListResourceAudit::class,
        );

        // Integrator ruling 2026-10-10 15:13Z: a whole-population read is a declaration, never a
        // fallback. Enumerate every resource that opts into it so the host's deliberate list is visible.
        $this->app->bind(GlobalReadBoundaryAudit::class, fn () => GlobalReadBoundaryAudit::forApp());
        $this->app->make(BeamDoctorManifest::class)->register(
            'splicewire/laravel-beam',
            GlobalReadBoundaryAudit::class,
        );

        $this->app->bind(ScopedReadAuthenticationAudit::class, fn () => ScopedReadAuthenticationAudit::forApp());
        $this->app->make(BeamDoctorManifest::class)->register(
            'splicewire/laravel-beam',
            ScopedReadAuthenticationAudit::class,
        );

        // ADR-0230 — the read-side twin of UndeclaredAffordanceAudit: counts a resource a guest can REACH
        // that declares no Public Read, now that the read guard refuses a guest one. Warn-level and
        // registry-side, on the same "counted until zero" schedule as the affordance audit.
        $this->app->bind(GuestReadablePublicReadAudit::class, fn () => GuestReadablePublicReadAudit::forApp());
        $this->app->make(BeamDoctorManifest::class)->register(
            'splicewire/laravel-beam',
            GuestReadablePublicReadAudit::class,
        );

        // particle-doctrine-followups #12: the client-runtime contract check. Advisory, and registered
        // UNCONDITIONALLY (a plain DoctorAudit — deliberately NOT behind the surgeon-installed guard,
        // matching the ux-prototype precedent): a missing or non-conforming `@/lib/api`/`@/lib/routes`
        // breaks the generated client at compile time in any host, surgeon or no surgeon. The fix is
        // host-owned (`vendor:publish --tag=beam-client-runtime`, or write the module), so this is a
        // nudge with a named fix, not a gate.
        $this->app->bind(ClientRuntimeContractAudit::class, fn () => ClientRuntimeContractAudit::forApp());
        $this->app->make(BeamDoctorManifest::class)->register(
            'splicewire/laravel-beam',
            ClientRuntimeContractAudit::class,
        );

        // competitive-landscape 06: a code sample in marketing copy that names something the estate does
        // not provide. Two defects of this class shipped on `/beam` — a fabricated `BeamSchema`, and
        // `php artisan make:particle-resource` in three places where the registered name is
        // `splicewire:beam:make:particle-resource` — and the second was found only because a survey went
        // looking. Advisory: whether a host publishes marketing copy, and which spellings it is allowed to
        // use pre-launch, are facts about the HOST. Beam ships no default population, so an unconfigured
        // host reads inconclusive rather than clean; a host points it at its own island source and at
        // whatever carries its prose through `beam.core.marketing_copy` (at splicewire/splicewire the prose
        // is a particle payload, NOT the disk projection beside it). Registered on the MANIFEST ONLY —
        // registering an audit in both places double-renders it (api-surface-coherence 143).
        $this->app->bind(MarketingSampleAudit::class, fn () => MarketingSampleAudit::forApp());
        $this->app->make(BeamDoctorManifest::class)->register(
            'splicewire/laravel-beam',
            MarketingSampleAudit::class,
        );

        // prove-the-beam-starter 12: `beam.install.desired-state` — R1–R7, the measured definition of what a
        // correct beam-tier install produces, as a program rather than as prose (01 ruling 1). Advisory, and
        // there is no argued exception: every requirement is a fact about a HOST, and five of the seven are
        // about a process that has already exited or a live HTTP server, so those report
        // `Finding::inconclusive()` in their satisfied state rather than a green tick over a check that never
        // ran. Bound lazily — it reads the finished route table.
        $this->app->bind(InstallDesiredStateAudit::class, fn () => InstallDesiredStateAudit::forApp());
        $this->app->make(BeamDoctorManifest::class)->register(
            'splicewire/laravel-beam',
            InstallDesiredStateAudit::class,
        );

        // particle-doctrine-followups #14: the schema leg's first drift guard. Advisory (a
        // regeneration backlog that fails the build is just a blocked build) and unconditional here —
        // its forApp() degrades to a stated skip when data-schemas isn't installed, mirroring
        // SchemaRoundTripAudit's presence-conditionality.
        $this->app->bind(SchemaProjectionDriftAudit::class, fn () => SchemaProjectionDriftAudit::forApp());
        $this->app->make(BeamDoctorManifest::class)->register(
            'splicewire/laravel-beam',
            SchemaProjectionDriftAudit::class,
        );

        // The OPTIONAL public intake door (ticket 04) — mounted only when the host opts in. Deny-default
        // still guards it (a schema must be allow-listed), so mounting alone opens nothing.
        if (config('beam.core.intake.enabled', false)) {
            $this->registerIntakeRoute();
        }

        // localization 16: the client catalog endpoint, and its fingerprint artifact in optimize / optimize:clear.
        $this->registerClientCatalogRoute();
        // localization 46: optimize:clear calls the clear task as a command NAME, so it names a flag-free command.
        $this->optimizes(optimize: 'beam:lang:fingerprint', clear: 'beam:lang:fingerprint-clear', key: 'beam-lang-fingerprint');

        // Attributed-realm registration (realm-architecture ticket 08 slice D). Realms are ~4
        // (admin·tenant·user·docs), so a filesystem scan is overkill — register the configured
        // realm-marker classes EXPLICITLY. Each is reflected for its `#[Realm]`-family attribute,
        // projected into a RealmDefinition, and self-registered onto the singleton RealmRegistry —
        // ADDITIVE onto the three imperative base realms (last-wins by key). Vocabulary lives in beam.
        $this->registerRealms();

        // Resource DECLARATION discovery (ADR-0156). Reflect the configured #[ParticleResource] classes +
        // scan the configured discover-paths into beam's singleton ParticleResourceRegistry, which frame's
        // manifest machinery reads through the ResourceRegistry port (via ParticleResourceRegistryAdapter). This
        // is the discovery wiring that used to live in frame's FrameServiceProvider — moved here because the
        // #[ParticleResource] opinion is beam's.
        $this->discoverResources();

        // Attributed REST/op discovery (ADR-0116/0160): the runtime twin of #[ParticleResource] discovery.
        // Reflect the configured #[ParticleResource] / #[ParticleOp] Data classes (+ discover-paths) into
        // the two particle registries, so a host declares a REST resource / named op ON its Data class
        // instead of hand-registering it from a provider. Closures the attribute can't carry are resolved
        // from `public static` convention methods on the annotated class.
        $this->discoverParticleAttributes();

        // The data-filters resources that back the FILTERABLE particle resources declared just above.
        // AFTER discovery, deliberately: the guard below asks data-filters what it already holds, and
        // the model port it leaves empty resolves off the particle registry discovery has just filled.
        $this->declareFilterResources();
        $this->declareResourceRegistryOptions();

        // The event catalog's own registrars, attached on `booted()` rather than here — measured, not
        // cautious. Every `register()` validates the event name's prefix against the LIVE resource keys,
        // and the flagship host declares its twenty-odd resources from an APP provider's boot(), which
        // runs after every package provider's. Filling in beam's own boot() would therefore fan
        // `{resource}.persisted` out over an estate of two, and a host package registering
        // `compositions.render.completed` would be rejected for a resource that exists three providers
        // later. `booted()` is the only point at which "the live resource keys" is a settled question.
        //
        // ⚠️ `attach()` is EventTypeRegistry's own, not the composed store's: `BasicRegistry::attach()`
        // hands the registrar the store and every write would bypass that validation silently. See the
        // registry's class docblock.
        Event::listen(
            Events\BeamParticlePersisted::class,
            [Events\ParticlePersistedEventListener::class, 'handle'],
        );
        $this->app->booted(fn () => $this->registerEventTypes());

        // The discovery listing's auto-mount (api-surface-coherence 105). On `booted()` for the same
        // reason the event catalog is: its population is "every resource key with a stamped route", and
        // that is only a settled question once every provider — including the host's — has registered.
        if ((bool) config('beam.core.discovery.enabled', true)) {
            $this->app->booted(fn () => $this->app->make(ResourceDiscoveryAutoMounter::class)->mount());
        }
        // No describe() call belongs here. Registry-kernel 38 added one for five accumulator
        // registries, 73 added six more — and 73's own cutover then DELETED the act entirely:
        // membership is baked and lazily resolved, so `#[IsRegistry]` IS the description
        // ({@see Surgeon\UnindexedRegistryAudit}, which carries the reasoning at its remedy text).
        // What the cutover left behind was an `$this->app->booted()` closure wrapping a foreach over
        // eleven class-strings with an EMPTY body and no `$index` in scope — dead since then, under
        // 40 lines of comment arguing for the timing of a call that no longer exists. Removed here.
        //
        // ⚠️ If a future reader finds a registry missing from `popcorn:registries` or
        // `RegistryIndex::routeTo()`, do NOT reinstate a describe() loop — that is the regression the
        // audit's remedy text warns about by name. The three real causes are a stale baked membership
        // list (`popcorn:registries:cache`), a class outside every bake scan root, or a host that
        // cannot resolve it (`RegistryIndex::unresolvable()`).

        // Frame OS ticket 08 (ADR-0013 §2): beam is the authority that unifies the two authorization
        // planes. Register a Laravel Gate ability per KNOWN feature key (`entitlement:{key}`) delegating to
        // the entitlement gate (which consults the bound kernel EntitlementResolver) — so the feature plane
        // (`Gate::allows('entitlement:workbench.enter')`) and the per-action plane (`Gate::allows('song',
        // $song)`) answer one uniform predicate. Inert by default: with no `app.entitlements` configured
        // and the null resolver, no abilities register that would ever pass.
        $this->registerEntitlementAbilities();

        // A hook is deleted when its subject is (api-surface-coherence 38 / 12 §1) — nulling the morph
        // would silently promote a one-record subscription into a firehose over the whole resource. A
        // polymorphic reference cannot carry a database FK, so it is a wildcard Eloquent listener;
        // {@see HookSubjectPruner} carries the memo that keeps it off the hot path of every delete in
        // the host, and the `saved`/`deleted` hooks below are what keep that memo honest in a
        // long-lived queue worker.
        Event::listen('eloquent.deleted: *', [HookSubjectPruner::class, 'handle']);
        Hook::saved(fn () => HookSubjectPruner::forget());
        Hook::deleted(fn () => HookSubjectPruner::forget());

        // The tripwire against the one registration idiom that cannot work (particle-contribution-seam
        // ticket 07): `afterResolving()` on a particle registry beam has ALREADY resolved above. The guard
        // arms an `Application::booted()` callback rather than checking inline, because a package that
        // boots after beam has not registered its hook yet at this point in the order.
        (new DeadResolvingHookGuard($this->app))->arm();

        $this->registerFamilyTailwindAudits();
    }

    /**
     * The two family-Tailwind audits, registered DOWN into beam's own doctor manifest — ADVISORY, and
     * the token contract ordered behind the coverage check because it is a tier below it.
     *
     * They ride {@see BeamDoctorManifest} rather than surgeon's `BuiltInAudits` for reach: beam is
     * installed at every affected root, and at least one of them (`beam-pilot-gcp-cloud-run`) has no
     * surgeon at all. Beam-core's own audits are otherwise hardcoded in {@see BeamDoctorCommand} — these
     * two are deliberately not, because they carry no bespoke `run(...)` inputs (the whole read is behind
     * {@see FamilyTailwindScan}) and so satisfy the argument-free {@see DoctorAudit}
     * contract the manifest exists to run.
     *
     * ⚠️ `gate: false` on both, and it is the AGENTS.md rule rather than caution: "does this host scan
     * this dist" and "does this host declare this token" are facts about the HOST, which its author
     * could not have gotten right, so neither may ever join an exit code.
     */
    protected function registerFamilyTailwindAudits(): void
    {
        if (! $this->app->bound(BeamDoctorManifest::class)) {
            return;
        }

        $manifest = $this->app->make(BeamDoctorManifest::class);

        $manifest->register(
            package: 'splicewire/laravel-beam',
            audit: FamilySourceCoverageAudit::class,
            gate: false,
            order: 120,
        );

        $manifest->register(
            package: 'splicewire/laravel-beam',
            audit: FamilyTokenContractAudit::class,
            gate: false,
            order: 121,
        );
    }

    /**
     * Whether the tenancy substrate package owns the `database/migrations/shared/` path (it registers that
     * directory into BOTH the central and Stancl tenant migrate passes from its own provider). When present,
     * beam-core must NOT also register it (double-registration would run each shared migration twice); when
     * ABSENT (a single-tenant host), beam-core registers it for the central pass so the shared tables migrate.
     * Detected by the provider class existing — the tenancy package ships it, and nothing else defines it.
     * Kept as a string (not an imported FQCN) because beam-core does NOT depend on beam-tenancy — this is an
     * OPTIONAL-package probe, and a `use` import would misread as a hard dependency edge.
     */
    protected function sharedMigrationsOwnedByTenancy(): bool
    {
        return class_exists('Splicewire\Beam\Tenancy\BeamTenancyServiceProvider');
    }

    /**
     * Frame OS ticket 08 (ADR-0013 §2/§4): define an `entitlement:{key}` Gate ability per known feature
     * key, each delegating to the {@see EntitlementGate}. The key universe is {@see EntitlementKeyUniverse}
     * (`app.entitlements` ∪ `beam.core.entitlements.keys` ∪ contributed sources). The ability ignores the
     * resolved user argument and asks the gate for the ambient principal ($user) so both a request-time user
     * and a null/tenant principal route through the one resolver. Skipped entirely when the kernel resolver
     * contract is unbound (a bare install without permission-cascade) — the gate stays byte-for-byte inert.
     *
     * tutorial-dx 04: the universe is read lazily, so a key is defined whenever it becomes known, at three moments:
     *   - here, at beam's boot (as before);
     *   - once the app has booted, after every provider's `boot()`, so a key a host declares in its own `boot()` is
     *     defined before any request. This pass, not the before callback, is what reaches `Gate::forUser()` and so
     *     `$user->can()`: forUser() COPIES the abilities array, so a definition added during a check never reaches
     *     the copy making it;
     *   - on a check, by the `Gate::before` of {@see registerEntitlementBefore()}, which also enforces Exec ADR-0001.
     *     (A key that only becomes known after boot, through config, reaches `Gate::allows` and `can:` middleware on
     *     first check, and a forUser() copy from the next one; a contributed source is defined as it is contributed.)
     * A key already defined, by the host or an earlier pass, is never redefined.
     */
    protected function registerEntitlementAbilities(): void
    {
        if (! $this->app->bound(EntitlementResolver::class)) {
            return;
        }

        $gate = $this->app->make(Gate::class);
        $universe = $this->app->make(EntitlementKeyUniverse::class);
        $defineKnown = function () use ($gate, $universe): void {
            foreach ($universe->keys() as $key) {
                $this->defineEntitlementAbility($gate, $key);
            }
        };

        $defineKnown();
        $this->app->booted($defineKnown);
        $universe->whenContributed($defineKnown);
    }

    /**
     * The registration of the permission cascade's credential-scope gate (fleet ADR 0006; credential-scope 02 moved
     * the gate itself from beam into `rushing/laravel-permission-cascade`, where it fails closed): for the acting
     * principal under a scoped credential every Gate decision must resolve to a name the token carries, and an unnamed
     * one is refused ({@see CredentialScopeGate::before()}). Attached at first resolution, beside the entitlement
     * before, so spatie's permission before (which answers a held permission `true`) and a host's superuser before
     * cannot answer first. It only refuses or says nothing; an unscoped call (no bound resolver, a session, a `*` token)
     * is untouched. Its refusals are coded: the message comes from {@see AccessError} in the request's locale.
     */
    protected function registerCredentialScopeBefore(Gate $gate): void
    {
        CredentialScopeRefusal::describeUsing(static fn (string $code, array $params): ?string => AccessError::tryFrom($code)
            ?->message(['key' => (string) ($params['ability'] ?? '')]));

        $gate->before(fn ($user = null, $ability = null, $arguments = []) => $this->app->make(CredentialScopeGate::class)
            ->before($user, $ability, $arguments));
    }

    /**
     * tutorial-dx 04: the `Gate::before` for `entitlement:{key}`, attached the moment the Gate is first resolved
     * (`callAfterResolving` from {@see packageRegistered()}), the earliest point a before callback can exist, so it
     * runs ahead of every before callback a host or package adds in its own boot. For an `entitlement:{key}` check:
     *   - a KNOWN key (in the {@see EntitlementKeyUniverse}): define its ability if missing, return null. It never
     *     answers, so the ability, a host's own definition and every later before callback decide;
     *   - an UNKNOWN key the host did not define itself: return FALSE. Exec ADR-0001's "an undefined key denies
     *     everyone" then holds even against a later allow-all before callback (a super-admin, a wildcard), which
     *     would otherwise authorize a key nothing declares;
     *   - an UNKNOWN key the host DID define as an ability: return null, and the host's definition decides.
     * Every other ability, and every check while the kernel resolver is unbound, returns null untouched.
     *
     * RESIDUAL: Laravel runs before callbacks in registration order and the first non-null answer wins. A before
     * callback registered before this one (only possible for code that resolved the Gate and added it before beam's
     * register phase) still answers first, an allow-all included.
     */
    protected function registerEntitlementBefore(Gate $gate): void
    {
        $gate->before(function ($user = null, $ability = null) use ($gate) {
            if (! is_string($ability) || ! str_starts_with($ability, 'entitlement:') || ! $this->app->bound(EntitlementResolver::class)) {
                return null;
            }

            $key = substr($ability, strlen('entitlement:'));

            if ($this->app->make(EntitlementKeyUniverse::class)->knows($key)) {
                $this->defineEntitlementAbility($gate, $key);

                return null;
            }

            return $gate->has($ability) ? null : false;
        });
    }

    /** Define `entitlement:{key}` unless something (the host, an earlier pass) already has. */
    protected function defineEntitlementAbility(Gate $gate, string $key): void
    {
        if ($gate->has('entitlement:'.$key)) {
            return;
        }

        $gate->define(
            'entitlement:'.$key,
            fn ($user = null) => $this->app->make(EntitlementGate::class)
                ->allows($key, $user),
        );
    }

    /**
     * Boot-time #[ParticleResource] / #[ParticleOp] / #[ParticleRelative] discovery into the three
     * particle registries — the REST/op/edge sibling of {@see self::discoverResources()} (which feeds the
     * admin manifest). Reads
     * `beam.core.particle.classes` / `.discover_paths`. Absent config ⇒ no-op (every existing host that
     * hand-registers its resources from a provider is unchanged; the two seams coexist).
     */
    protected function discoverParticleAttributes(): void
    {
        $classes = config('beam.core.particle.classes', []);
        $paths = config('beam.core.particle.discover_paths', []);

        // Beam's OWN declaration ROOTS, always scanned — they are not a host's to name.
        //
        // This is `particle-contribution-seam` ticket 07's ratified idiom applied to the owner itself:
        // a package registers its own declarations rather than waiting for a host to list their FQCNs.
        // The estate-wide `discover_paths` points at the HOST's `app_path('Data')`, which a beam class
        // can never be inside, so without this a beam declaration would reach a registry only where some
        // host happened to name it — the exact defect ADR-0214 §5 removed for beam-ux.
        //
        // ⚠️ It used to be a hand-written FQCN list (`PARTICLE_DECLARATIONS`, one entry), and that was a
        // MISREAD of 07 rather than an implementation of it: "a package registers its own declarations"
        // became *list your own FQCNs* when it could simply have been *scan your own directory*. The
        // list held `BeamSchemaData` and silently omitted `GitRepoData`, `HookData` and `ResetHookOp` —
        // three declarations that reached a registry only where a host's `frame.resources` named them.
        // Nothing reported the omission, because a hand-list cannot report what its author forgot.
        //
        // Registration is idempotent by key (last wins), so a host that also lists these classes during
        // a migration window registers the same declaration twice and gets the same result. The
        // `$classes` argument is untouched — an explicit list is still the cheap door, and is what a
        // caller with a class-string rather than a directory should keep using.
        $paths = [...self::PARTICLE_DECLARATION_PATHS, ...$paths];

        (new AttributedParticleDiscovery(
            $this->app->make(ParticleResourceRegistry::class),
            $this->app->make(ParticleOperationRegistry::class),
            $this->app->make(ParticleRelativeRegistry::class),
        ))->discover($classes, $paths);
    }

    /**
     * The Options Sources behind the particle resource registry's picker facets
     * ({@see ResourceRegistryBacking::OPTIONS}). Registered by beam because the backing is beam's: any host
     * that declares a resource over it gets working pickers without restating six closures. Each resolves
     * the backing per call through the CURRENT container (`app()`, never the boot-time `$this->app` a closure would
     * otherwise capture — a worker that sandboxes the application per request hands the request its own), so a
     * domain is always the current actor's visible set, and empty for an actor who may not read the area.
     *
     * Guarded like {@see declareFilterResources()}: without data-filters there is no options registry.
     */
    protected function declareResourceRegistryOptions(): void
    {
        if (! $this->app->bound(DataFilterManager::class)) {
            return;
        }

        $filters = $this->app->make(DataFilterManager::class);

        foreach (ResourceRegistryBacking::OPTIONS as $facet => $handle) {
            $filters->options($handle, static fn (?string $search = null): array => app(ResourceRegistryBacking::class)->options($facet, $search));
        }
    }

    /**
     * Register the hooks query extension without replacing host-provided wiring.
     * The model is resolved from the particle resource; filtering is derived from its Data attributes.
     */
    protected function declareFilterResources(): void
    {
        if (! $this->app->bound(FilterResourceRegistry::class)) {
            return;
        }

        $registry = $this->app->make(FilterResourceRegistry::class);

        if ($registry->has('hooks')) {
            return;
        }

        $registry->registerDefinition(new FilterResourceDefinition(
            key: 'hooks',
            data: HookData::class,
            query: HookResourceQuery::class,
        ));
    }

    /**
     * Every directory inside beam that may hold a `#[ParticleResource]` / `#[ParticleOp]` /
     * `#[ParticleRelative]` declaration.
     *
     * Directories rather than class-strings, deliberately: a new declaration next to its siblings is
     * then registered by existing as a file, which is the only version of this that cannot rot. Both
     * roots are small (beam's `Data` holds 8 files, `Particle/Ops` holds 1), and an unattributed class
     * under either is ignored rather than an error.
     *
     * @var list<string>
     */
    protected const PARTICLE_DECLARATION_PATHS = [
        __DIR__.'/Data',
        __DIR__.'/Particle/Ops',
    ];

    /**
     * Fill the publishable-event catalog: the `BeamParticlePersisted` fan-out (one `{resource}.persisted`
     * entry per particle resource that has a model), then any `#[BeamEvent]`-annotated event classes the
     * host has opted into scanning.
     *
     * Both are {@see Registrar}s attached to the registry ITSELF rather than to its composed store, which
     * is what keeps every write behind the registration-time validation. Order matters only in that the
     * fan-out runs first: it is the one source that cannot name a duplicate, so a collision between it
     * and a host declaration is reported against the host's own class.
     *
     * `beam.core.events.discover_paths` / `.classes` are empty by default and the scan is skipped
     * entirely when they are — a fresh beam host gets the persisted fan-out and nothing else.
     */
    protected function registerEventTypes(): void
    {
        $events = $this->app->make(EventTypeRegistry::class);

        $events->attach(new ParticlePersistedEventRegistrar(
            $this->app->make(ParticleResourceRegistry::class),
        ));

        // The `hooks` resource's own two lifecycle names (api-surface-coherence 38 / 12 §8). Attached
        // AFTER the persisted fan-out for the same reason that one goes first: the fan-out is the only
        // source that cannot name a duplicate, so a collision between it and anything else is reported
        // against the other claimant.
        $events->attach(new HookEventRegistrar);

        $classes = (array) config('beam.core.events.classes', []);
        $paths = (array) config('beam.core.events.discover_paths', []);

        if ($classes === [] && $paths === []) {
            return;
        }

        $events->attach(new BeamEventRegistrar($paths, $classes));
    }

    /**
     * Register the two particle route macros so a host mounts the generic particle surface declaratively
     * instead of hand-wiring {@see ParticleController} / {@see ParticleOperationController} against their
     * `RESOURCE`/`NAME` route defaults:
     *
     *   Route::particleResource('timeline-projects', 'timeline_project', ['only' => ['index', 'show']])
     *      → GET       {uri}      → index    ({names}.index)
     *        GET    {uri}/{id}    → show     ({names}.show)
     *        POST      {uri}      → store    ({names}.store)
     *        PUT|PATCH {uri}/{id} → update   ({names}.update)
     *        DELETE {uri}/{id}    → destroy  ({names}.destroy)
     *      each stamped with `->defaults(ParticleController::RESOURCE, $resourceKey)`. Options:
     *        - 'only'             verb subset (default all five; read-only is `['index','show']`, etc.)
     *        - 'names'            route-name prefix (default: the resource key with '-' → '_')
     *        - 'idConstraint'     'uuid' to constrain {id} with whereUuid (default: unconstrained)
     *        - 'controller'       route through a dedicated ParticleController subclass instead of the
     *                             generic {@see ParticleController} (still stamped with the `_particle`
     *                             default, so it keeps the auto-`@group`); default: the generic controller
     *
     *   Particle::ops('timeline-projects', 'timeline_project', 'regenerate')
     *      → {method} {uri}[/{coordinate}…]/{op} → invoke  ({resourceKey}.{op}, or the 'name' override)
     *        the coordinates being the declared subject's pathParameters() — {id} by default (ticket 20)
     *      stamped with the operation controller's RESOURCE + NAME defaults.
     *
     *      ⚠️ Two of the options this line used to list have MOVED ONTO THE DECLARATION
     *      (particle-operation-surface 14): 'method' is `#[ParticleOp(method: HttpMethod::Get)]` and
     *      'idConstraint' is `#[ParticleOp(idConstraint: IdConstraint::Uuid)]`. The option keys are
     *      still read, as a migration fallback with a deletion condition — see
     *      {@see ParticleMounter::op()}. Do not write new call sites against them. The one option that
     *      is genuinely a MOUNT fact and stays is 'name', the route-name override.
     *
     * ⚠️ This whole docblock speaks in `Route::particleResource()`/`Route::particleOp()`, macros
     * api-surface-coherence 93 DELETED. `Particle::mount()` / `Particle::ops()` are the doors; the
     * spellings above survive only as a shape sketch and must not be copied into a call site.
     */

    /**
     * Explicit attributed-realm registration: reflect each configured realm-marker class and register its
     * projected {@see RealmDefinition} onto the singleton {@see RealmRegistry}. No filesystem scan — realms
     * are a small fixed set, so the host lists its marker classes in `beam.core.realms.classes`.
     */
    protected function registerRealms(): void
    {
        $registry = $this->app->make(RealmRegistry::class);

        foreach (config('beam.core.realms.classes', []) as $markerClass) {
            $registry->registerClass($markerClass);
        }
    }

    /**
     * Boot-time #[ParticleResource] discovery into beam's singleton {@see ParticleResourceRegistry}.
     *
     * The explicit `resources.classes` list is ALWAYS honoured (it is cheap). The discover-path SCAN is
     * where the cost lives, so it is cached: when the {@see FrameResourceManifest} exists (a host ran
     * `splicewire:beam:frame:cache`), boot registers the cached class-strings directly — no `Finder` walk. Only when
     * the cache is absent (dev) does it fall back to a live scan. Reads `beam.core.resources.classes` /
     * `.discover_paths`, falling back to frame's legacy `frame.resources` / `frame.discover_paths` keys.
     */
    protected function discoverResources(): void
    {
        $registry = $this->app->make(ParticleResourceRegistry::class);
        $registry->registerClass(SavedFilterData::class);
        \Illuminate\Support\Facades\Gate::policy(SavedFilter::class, SavedFilterPolicy::class);

        // The explicit list is always registered, cache or no cache.
        $explicit = config('beam.core.resources.classes', config('frame.resources', []));

        foreach ($explicit as $class) {
            $registry->registerClass($class);
        }

        $cached = $this->app->make(FrameResourceManifest::class)->read();

        if ($cached !== null) {
            // Fast path: the cached manifest already resolved the scan — register directly, no filesystem walk.
            foreach ($cached as $class) {
                $registry->registerClass($class);
            }

            return;
        }

        // Dev fallback: no manifest — live-scan the discover-paths, through the kernel's own reader.
        //
        // ⚠️ **The estate's FIRST live registrar attach** (registry-kernel ticket 53, paying ticket 19
        // D3's clause and ticket 07's four-times-relayed criterion). Three properties are load-bearing
        // and all three are asserted by `ParticleResourceRegistrarOrderingTest`:
        //
        //  - it is attached in the OWNER's own `boot()`, so it runs before any consumer provider boots
        //    and hand-registers — explicit registration lands second and wins by `OnKeyDuplicate::Supersede`
        //    alone, with no tier, no branch and no precedence rule (07 D9);
        //  - `attach()` FILLS IMMEDIATELY, so "when did you call attach" IS the ordering rule — there is
        //    no second `fill()` for anyone to put in the wrong place (24 D2);
        //  - the key comes off the projected entry through `HasRegistryKey` (`ParticleResource::$key`).
        //    `AttributeRegistrar` THROWS rather than deriving one from a class name, so there is no
        //    name-derived fallback to land in by accident.
        //
        // `registerClass()` stays for the explicit-list and cached-manifest paths above; what moves here
        // is the SCAN, which is what the registrar reads.
        $registry->attach(new AttributeRegistrar(
            paths: (array) config('beam.core.resources.discover_paths', config('frame.discover_paths', [])),
            attribute: ParticleResourceAttribute::class,
            project: fn (string $class) => AttributedParticleDiscovery::resourceFromAttribute($class),
            instanceof: false,
        ));
    }

    /**
     * Mount POST /beam/intake/{schema} onto {@see PublicIntakeController}, with the configured throttle
     * and — when enabled, as the publishable config ships it — the honeypot. The `{schema}` param is a schema stem/ref, so it may
     * contain slashes.
     */
    /**
     * Mount GET beam/localization/catalog/{locale}/{realm?} onto the client catalog endpoint (localization 16), under the
     * host's configured middleware: its own authorization for its beam routes.
     */
    protected function registerClientCatalogRoute(): void
    {
        Route::get('beam/localization/catalog/{locale}/{realm?}', Localization\Client\Http\ClientCatalogController::class)
            ->middleware((array) config('beam.localization.client_catalog_middleware', ['web']))
            ->name('beam.localization.catalog');
    }

    protected function registerIntakeRoute(): void
    {
        $middleware = ['throttle:'.config('beam.core.intake.throttle', '5,1')];

        if (config('beam.core.intake.honeypot.enabled', false)) {
            $middleware[] = HoneypotMiddleware::class;
        }

        Route::post('beam/intake/{schema}', PublicIntakeController::class)
            ->where('schema', '.*')
            ->middleware($middleware)
            ->name('beam.intake.submit');
    }
}
