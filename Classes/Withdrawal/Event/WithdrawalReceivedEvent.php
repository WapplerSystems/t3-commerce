<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Withdrawal\Event;

/**
 * A withdrawal was submitted and stored; the acknowledgement mail is sent. $order is null when no order matched the
 * entered order number and e-mail address (the shop has to clarify it). For ERP and ticket systems.
 */
final readonly class WithdrawalReceivedEvent
{
    /**
     * @param array<string, mixed> $withdrawal
     * @param array<string, mixed>|null $order
     */
    public function __construct(
        public array $withdrawal,
        public ?array $order,
    ) {}
}
