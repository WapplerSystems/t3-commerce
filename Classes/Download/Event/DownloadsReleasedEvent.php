<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Download\Event;

/**
 * New download purchases of an order were created (after payment). The plain tokens are not part of the event – they
 * only go into the customer's mail. For licence keys, ERP or own notifications.
 */
final readonly class DownloadsReleasedEvent
{
    /**
     * @param array<string, mixed> $order
     * @param list<array<string, mixed>> $purchases the new purchase rows (token = hash)
     */
    public function __construct(public array $order, public array $purchases) {}
}
