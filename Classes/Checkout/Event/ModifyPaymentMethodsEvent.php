<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Checkout\Event;

use WapplerSystems\Commerce\Cart\View\CartView;
use WapplerSystems\Commerce\Checkout\CheckoutData;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;

/**
 * Payment methods offered at checkout, after country, currency, groups, total, shipping method and provider
 * availability were applied ("fee" key, decimal string). Remove methods (e.g. invoice only for known customers) or
 * change a fee before the customer's choice is matched.
 */
final class ModifyPaymentMethodsEvent
{
    /**
     * @param list<array<string, mixed>> $methods records plus "fee"
     * @param array<string, mixed>|null $shippingMethod the chosen shipping method (null: nothing to ship)
     */
    public function __construct(
        private array $methods,
        public readonly CartView $cart,
        public readonly CheckoutData $data,
        public readonly CheckoutSettings $settings,
        public readonly ?array $shippingMethod,
        public readonly string $total,
        public readonly int $feUser,
    ) {}

    /** @return list<array<string, mixed>> */
    public function getMethods(): array
    {
        return $this->methods;
    }

    /** @param list<array<string, mixed>> $methods each with "uid", "title", "provider", "fee" */
    public function setMethods(array $methods): void
    {
        $this->methods = array_values($methods);
    }
}
