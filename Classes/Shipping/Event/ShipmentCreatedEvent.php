<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Shipping\Event;

/** A shipment was stored (after the commit) – for ERP, warehouse or carrier integrations. */
final readonly class ShipmentCreatedEvent
{
    /**
     * @param array<string, mixed> $order order row after the shipment (status may be "shipped" now)
     * @param array<string, mixed> $shipment with "items"
     */
    public function __construct(
        public array $order,
        public array $shipment,
        public bool $complete,
    ) {}
}
