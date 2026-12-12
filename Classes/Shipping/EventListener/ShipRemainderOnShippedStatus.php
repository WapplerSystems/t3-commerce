<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Shipping\EventListener;

use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use WapplerSystems\Commerce\Order\Event\OrderStatusChangedEvent;
use WapplerSystems\Commerce\Shipping\ShipmentService;

/**
 * Setting an order to "shipped" directly (status button, ERP) ships whatever is left in one shipment with the order's
 * tracking number – so the list of shipments always adds up. The status mail is sent by the workflow, not here.
 */
final readonly class ShipRemainderOnShippedStatus
{
    public function __construct(
        private ShipmentService $shipments,
        private LoggerInterface $logger,
    ) {}

    #[AsEventListener(identifier: 'ws-commerce/ship-remainder')]
    public function __invoke(OrderStatusChangedEvent $event): void
    {
        if ($event->newStatus !== 'shipped') {
            return;
        }
        $remaining = array_filter(array_map(static fn(array $e) => $e['remaining'], $this->shipments->shippable($event->order)));
        if ($remaining === []) {
            return;
        }
        $tracking = trim((string)($event->order['tracking_number'] ?? ''));
        try {
            $this->shipments->create((int)$event->order['uid'], $remaining, '', str_contains($tracking, ',') ? '' : $tracking, 'Status set to shipped', false, null);
        } catch (\Throwable $e) {
            $this->logger->error('Order {number}: shipment for the remainder failed: {message}', ['number' => $event->order['order_number'] ?? '', 'message' => $e->getMessage()]);
        }
    }
}
