<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Order\Event;

/**
 * After an order was committed: the stock it booked. For ERP sync, purchasing or own notifications (the low-stock mail
 * of the extension is sent anyway if configured).
 */
final readonly class AfterStockBookedEvent
{
    /**
     * @param array<string, mixed> $order
     * @param array<int, int> $remaining product uid => stock after the order (may be negative with backorders)
     * @param list<int> $soldOut products at 0 or below now
     * @param list<array{uid: int, title: string, sku: string, stock: int}> $lowStock crossed the low-stock threshold
     */
    public function __construct(
        public array $order,
        public array $remaining,
        public array $soldOut,
        public array $lowStock,
    ) {}
}
