<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Pricing\Event;

use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Pricing\PriceResult;

/** Last word on a unit price: project code, ERP prices, later the catalog price rules. */
final class ModifyCalculatedPriceEvent
{
    /** @param array<string, mixed> $product raw product row the price is calculated for */
    public function __construct(
        public readonly array $product,
        public readonly PriceContext $context,
        private PriceResult $result,
    ) {}

    public function getResult(): PriceResult
    {
        return $this->result;
    }

    public function setResult(PriceResult $result): void
    {
        $this->result = $result;
    }
}
