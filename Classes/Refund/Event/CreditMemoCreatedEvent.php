<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Refund\Event;

/**
 * A credit memo was created (after the commit): refund the money at the payment provider, book it in the ERP.
 * The shop itself does not move money – an online refund is the job of the provider package or a listener.
 */
final readonly class CreditMemoCreatedEvent
{
    /**
     * @param array<string, mixed> $order the order after the refund (refunded_total updated)
     * @param array<string, mixed> $memo
     * @param list<array<string, mixed>> $items
     */
    public function __construct(public array $order, public array $memo, public array $items) {}
}
