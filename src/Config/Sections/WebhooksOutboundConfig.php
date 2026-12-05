<?php

namespace Splicewire\Beam\Config\Sections;

use Schemastud\DataSchemas\Attributes\ArrayItems;
use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Title;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Config\Attributes\ConfigKey;

/**
 * `webhooks /outbound` ({@see WebhooksSection}).
 */
class WebhooksOutboundConfig extends Data
{
    /**
     * @param  list<int>  $backoff
     */
    public function __construct(
        #[Title('Attempts'), Description('How many times a delivery is tried before it counts as failed.'), ConfigKey(env: 'WEBHOOKS_OUTBOUND_TRIES')]
        public int $tries,
        #[Title('Retry backoff'), Description('Seconds to wait before each retry, in order.'), ConfigKey, ArrayItems('integer')]
        public array $backoff,
        #[Title('Request timeout'), Description('Seconds to wait for the receiving endpoint to answer.'), ConfigKey(env: 'WEBHOOKS_OUTBOUND_TIMEOUT')]
        public int $timeout,
        #[Title('Header prefix'), Description('The prefix of the signature, event, delivery and hook headers on each delivery, X-Beam by default. A white-labelled host sets its own; a trailing dash is ignored.'), ConfigKey(env: 'WEBHOOKS_OUTBOUND_HEADER_PREFIX')]
        public string $header_prefix,
        #[Title('Failure threshold'), Description('Consecutive failed deliveries after which a hook is disabled until it is reset. Any success starts the count again.'), ConfigKey(env: 'WEBHOOKS_OUTBOUND_FAILURE_THRESHOLD')]
        public int $failure_threshold,
        #[Title('Stored response size'), Description('Bytes of each response body kept with the delivery record.'), ConfigKey(env: 'WEBHOOKS_OUTBOUND_RESPONSE_BODY_CAP')]
        public int $response_body_cap,
    ) {}
}
