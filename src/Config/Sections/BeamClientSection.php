<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Splicewire\Beam\Config\Attributes\ConfigKey;
use Splicewire\Beam\Config\Attributes\ConfigRoot;
use Splicewire\Beam\Config\ConfigSection;

/**
 * `beam.client` as a Config Section (ADR-0245; config-sections ticket 13): where `splicewire:beam:generate:client` and the
 * asset pipeline write the client SDK, what the generated code imports, and the SDK audits a host steers. Every key is
 * deploy-only and not overridable, as generated: each is a build-time path or class a host sets once.
 */
#[ConfigRoot(root: 'beam.client', title: 'Client SDK', description: 'Where this host generates its client SDK and types, and what the generated code imports.')]
class BeamClientSection extends ConfigSection
{
    /**
     * @param  list<string>  $undeclared_surface_population
     */
    public function __construct(
        #[Title('SDK output directory'), Description('Where the generated client SDK is written. Default: resources/js/generated.'), ConfigKey(env: 'BEAM_CLIENT_OUT_DIR')]
        public string $out_dir,
        #[Title('Emit stores'), Description('Also emit a store for each resource beside its hooks. Off by default; hooks are always emitted.'), ConfigKey(env: 'BEAM_CLIENT_EMIT_STORES')]
        public bool $emit_stores,
        #[Title('HTTP client module'), Description('The module the generated code imports its HTTP clients from.'), ConfigKey(env: 'BEAM_CLIENT_CLIENT_IMPORT')]
        public string $client_import,
        #[Title('Route resolver module'), Description('The module the generated code imports its route resolvers from.'), ConfigKey(env: 'BEAM_CLIENT_ROUTES_IMPORT')]
        public string $routes_import,
        #[Title('Route manifest sources'), Description('The route manifest source class for each realm the SDK covers.'), ConfigKey]
        public BeamClientSourcesConfig $sources,
        #[Title('Type tree'), Description('Where the TypeScript type tree is written, and the contributed-types file written beside it.'), ConfigKey]
        public BeamClientTypesConfig $types,
        #[Title('Asset pipeline'), Description('The generators splicewire:beam:generate:assets runs.'), ConfigKey]
        public BeamClientAssetsConfig $assets,
        #[Title('SDK audits'), Description('Settings for the doctor checks over the generated SDK and the hand-written code it replaces.'), ConfigKey]
        public BeamClientSurgeonConfig $surgeon,
        #[Title('Undeclared-surface artifact'), Description('Where splicewire:beam:undeclared-surface writes, and --check reads, the committed artifact. Unset: .beam/undeclared-surface.json at the host root.'), ConfigKey(env: 'BEAM_UNDECLARED_SURFACE_ARTIFACT')]
        public ?string $undeclared_surface_artifact,
        #[Title('Undeclared-surface population keys'), Description('Config keys that change which routes the undeclared-surface audit sees, such as a flag that mounts routes. The artifact records their values, and --check refuses to compare when one differs.'), ConfigKey]
        public array $undeclared_surface_population,
    ) {}
}
