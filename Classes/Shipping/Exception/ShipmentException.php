<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Shipping\Exception;

/** A shipment was refused; $reason is a label key suffix (shipment.error.<reason>), nothing was written. */
final class ShipmentException extends \RuntimeException
{
    /** @param list<string|int> $arguments */
    public function __construct(public readonly string $reason, public readonly array $arguments = [])
    {
        parent::__construct($reason . ' ' . json_encode($arguments), 1766000001);
    }
}
