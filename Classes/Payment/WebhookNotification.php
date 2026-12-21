<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Payment;

/**
 * A checked webhook call of a provider: the payment of a sale changed ($status), or – with $refund – money went back
 * (refund, reversal) on the sale named by $reference.
 */
final readonly class WebhookNotification
{
    /** @param string $status of the sale ('paid', 'pending', 'failed'); with $refund the status of the refund ('refunded', 'pending', 'failed') */
    public function __construct(
        /** unique id of the event at the provider (duplicates are processed once) */
        public string $eventId,
        public string $eventType,
        /** provider reference of the transaction, as returned by start() */
        public string $reference,
        public string $status,
        public string $payload = '',
        public ?RefundNotice $refund = null,
    ) {}
}
