<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Order\Event;

/**
 * After an order was stored and committed (stock is booked, the cart is gone), before the payment is initiated
 * and before the mails are sent. For ERP export, accounting, notifications.
 */
final readonly class OrderPlacedEvent
{
    /**
     * @param array<string, mixed> $order
     * @param list<array<string, mixed>> $items
     */
    public function __construct(public array $order, public array $items) {}
}
