<?php

declare(strict_types=1);

namespace Nuvion\Laravel\Events;

/** A signed webhook, once per body. The signature proves the sender, not that the record is current: read it before acting. */
final class WebhookReceived
{
    /** @param array<string, mixed> $event */
    public function __construct(public readonly array $event) {}
}
