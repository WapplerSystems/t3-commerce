<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Promotion\Condition;

/**
 * What the cart rule conditions know beyond the cart lines: delivery address and the chosen methods. The cart page
 * knows none of them (empty) – a condition on them is then not met, the checkout decides.
 */
final readonly class CartRuleContext
{
    public function __construct(
        public string $country = '',
        public string $zip = '',
        public int $shippingMethod = 0,
        public int $paymentMethod = 0,
    ) {}
}
