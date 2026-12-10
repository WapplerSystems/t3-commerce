<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Order\Event;

/** After the order status changed and was committed (e.g. shipped → ERP, canceled → accounting). */
final readonly class OrderStatusChangedEvent
{
    /** @param array<string, mixed> $order order row after the change */
    public function __construct(
        public array $order,
        public string $oldStatus,
        public string $newStatus,
        public int $backendUser,
    ) {}
}
