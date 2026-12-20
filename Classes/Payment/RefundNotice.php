<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Payment;

/**
 * Money that went back to the customer, as a provider reports it by webhook: a refund (started by the shop through a
 * credit memo, or by hand in the provider's account) or a reversal (chargeback, the provider took the money back).
 * The WebhookNotification carrying it names the sale (its reference).
 */
final readonly class RefundNotice
{
    /** @param 'refunded'|'pending'|'failed' $status */
    public function __construct(
        /** id of the refund at the provider (the reference of the shop's refund row, if the shop started it) */
        public string $reference,
        public string $status,
        public string $amount,
        public string $currency,
        /** a chargeback/reversal instead of a refund */
        public bool $reversal = false,
        /** the shop's request id the refund was started with ("wsc-refund-…"), '' if it was not the shop */
        public string $requestId = '',
        /** when the provider created the refund (0 = unknown) */
        public int $createdAt = 0,
    ) {}

    /** Started by the shop (credit memo with online refund)? */
    public function startedByShop(): bool
    {
        return str_starts_with($this->requestId, 'wsc-refund-');
    }
}
