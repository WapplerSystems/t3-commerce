<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Pricing\Event;

use WapplerSystems\Commerce\Pricing\DisplayPrice;
use WapplerSystems\Commerce\Pricing\PriceContext;

/**
 * Price shown in listings, the price index and as headline on the detail page ("from" price of configurable, grouped
 * and bundle products). Not binding – the cart prices again. Example: leave free trial variants out of the "from"
 * price. null = no price shown ("price on request").
 */
final class ModifyDisplayPriceEvent
{
    /** @param array<string, mixed> $product raw product row */
    public function __construct(
        public readonly array $product,
        public readonly PriceContext $context,
        private ?DisplayPrice $displayPrice,
    ) {}

    public function getDisplayPrice(): ?DisplayPrice
    {
        return $this->displayPrice;
    }

    public function setDisplayPrice(?DisplayPrice $displayPrice): void
    {
        $this->displayPrice = $displayPrice;
    }
}
