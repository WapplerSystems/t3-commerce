<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Message;

/** A credit memo (partial or full refund) was created. */
final readonly class CreditMemoCreatedMessage implements CommerceMessage
{
    public function __construct(
        public int $creditMemoUid,
        public int $orderUid,
        public string $number,
        public string $amount,
    ) {}
}
