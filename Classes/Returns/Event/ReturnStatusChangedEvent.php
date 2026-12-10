<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Returns\Event;

/**
 * A return request was created (oldStatus '') or changed its status: requested, approved, rejected, completed.
 * After the commit – e.g. create a return label, inform the warehouse or the ERP.
 */
final readonly class ReturnStatusChangedEvent
{
    /**
     * @param array<string, mixed> $order
     * @param array<string, mixed> $return
     */
    public function __construct(public array $order, public array $return, public string $oldStatus, public string $newStatus) {}
}
