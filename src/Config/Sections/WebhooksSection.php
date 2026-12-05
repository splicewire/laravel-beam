<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Splicewire\Beam\Config\Attributes\ConfigKey;
use Splicewire\Beam\Config\Attributes\ConfigRoot;
use Splicewire\Beam\Config\ConfigSection;

/**
 * `webhooks` as a Config Section (ADR-0245; config-sections ticket 13): beam's outbound webhook delivery, kept at the flat
 * `config/webhooks.php` (api-surface-coherence 37). Every key is deploy-only and not overridable, as generated.
 */
#[ConfigRoot(root: 'webhooks', title: 'Webhooks', description: 'How this host delivers outbound webhooks.')]
class WebhooksSection extends ConfigSection
{
    public function __construct(
        #[Title('Outbound delivery'), Description('Retries, timeouts and limits for each webhook this host sends.'), ConfigKey]
        public WebhooksOutboundConfig $outbound,
    ) {}
}
