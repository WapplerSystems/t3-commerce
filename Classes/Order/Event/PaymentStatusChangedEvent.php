<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Order\Event;

/**
 * After the payment status changed (manually in the module or by a payment provider). Listeners: release of
 * downloads on "paid", accounting, notifications. backendUser 0 = changed by a provider/webhook.
 */
final readonly class PaymentStatusChangedEvent
{
    /** @param array<string, mixed> $order order row after the change */
    public function __construct(
        public array $order,
        public string $oldStatus,
        public string $newStatus,
        public int $backendUser,
    ) {}
}
