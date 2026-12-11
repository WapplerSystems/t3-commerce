<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Checkout\Event;

use WapplerSystems\Commerce\Cart\View\CartView;
use WapplerSystems\Commerce\Checkout\CheckoutData;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;

/**
 * Shipping methods offered at checkout, after country, weight and costs ("cost" key, decimal string) were applied.
 * Remove methods, change a cost, sort – before the customer's choice is matched (an invalid choice falls back to the
 * first remaining method). Called for every calculation, also when the order is placed.
 */
final class ModifyShippingMethodsEvent
{
    /** @param list<array<string, mixed>> $methods records plus "cost" */
    public function __construct(
        private array $methods,
        public readonly CartView $cart,
        public readonly CheckoutData $data,
        public readonly CheckoutSettings $settings,
        public readonly string $deliveryCountry,
        public readonly string $weight,
        /** weight, dimensions and volume of what has to be shipped */
        public readonly ?\WapplerSystems\Commerce\Shipping\Shipment $shipment = null,
    ) {}

    /** @return list<array<string, mixed>> */
    public function getMethods(): array
    {
        return $this->methods;
    }

    /** @param list<array<string, mixed>> $methods each with "uid", "title", "cost", "pickup", "tax_class" */
    public function setMethods(array $methods): void
    {
        $this->methods = array_values($methods);
    }
}
