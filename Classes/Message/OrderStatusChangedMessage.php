<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Message;

/** Order status or payment status changed (backend, payment provider, scheduler). */
final readonly class OrderStatusChangedMessage implements CommerceMessage
{
    /** @param 'status'|'payment_status' $field */
    public function __construct(
        public int $orderUid,
        public string $orderNumber,
        public string $field,
        public string $from,
        public string $to,
    ) {}
}
