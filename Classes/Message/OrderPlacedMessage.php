<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Message;

/** An order was placed (committed). */
final readonly class OrderPlacedMessage implements CommerceMessage
{
    public function __construct(
        public int $orderUid,
        public string $orderNumber,
        public string $site,
    ) {}
}
