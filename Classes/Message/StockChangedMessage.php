<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Message;

/** An order booked stock: the remaining stock per product (negative with backorders). */
final readonly class StockChangedMessage implements CommerceMessage
{
    /**
     * @param array<int, int> $remaining product uid => stock after the order
     * @param list<int> $lowStock products that crossed the low-stock threshold
     */
    public function __construct(
        public int $orderUid,
        public array $remaining,
        public array $lowStock = [],
    ) {}
}
