<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Payment;

/** A checked webhook call of a provider. */
final readonly class WebhookNotification
{
    /** @param 'paid'|'pending'|'failed' $status */
    public function __construct(
        /** unique id of the event at the provider (duplicates are processed once) */
        public string $eventId,
        public string $eventType,
        /** provider reference of the transaction, as returned by start() */
        public string $reference,
        public string $status,
        public string $payload = '',
    ) {}
}
