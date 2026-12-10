<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Message;

/** A return request was created or changed its status. */
final readonly class ReturnStatusChangedMessage implements CommerceMessage
{
    public function __construct(
        public int $returnUid,
        public int $orderUid,
        public string $number,
        public string $status,
    ) {}
}
