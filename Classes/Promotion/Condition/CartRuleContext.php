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
        /** customer for "number of orders" / "revenue" (set by the engine) */
        public int $feUser = 0,
        public string $email = '',
        public string $site = '',
    ) {}

    public function withCustomer(int $feUser, string $email, string $site): self
    {
        return new self($this->country, $this->zip, $this->shippingMethod, $this->paymentMethod, $feUser, $email, $site);
    }
}
