<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Checkout;

use WapplerSystems\Commerce\Cart\View\CartView;
use WapplerSystems\Commerce\Promotion\CartDiscountResult;

/** Everything the checkout page shows and the order stores. Amounts as decimal strings with 2 places. */
final readonly class CheckoutSummary
{
    /**
     * @param list<array<string, mixed>> $shippingMethods records plus "cost"
     * @param list<array<string, mixed>> $paymentMethods records plus "fee"
     * @param array<int, array{rate: string, tax: string}> $lineTaxes cart line uid => tax
     * @param list<array{rate: string, amount: string}> $taxLines tax per rate, ascending
     */
    public function __construct(
        public CartView $cart,
        public bool $needsShipping,
        public bool $needsShippingAddress,
        public string $taxCountry,
        public array $shippingMethods,
        public ?array $shippingMethod,
        public array $paymentMethods,
        public ?array $paymentMethod,
        public string $goodsTotal,
        public string $shippingCost,
        public string $shippingTaxRate,
        public string $shippingTax,
        public string $paymentFee,
        public string $paymentTaxRate,
        public string $paymentTax,
        public array $lineTaxes,
        public array $taxLines,
        public string $taxTotal,
        public string $netTotal,
        public string $grandTotal,
        public bool $pricesIncludeTax,
        public string $currency,
        /** minimum value of the goods (site setting), '' = none */
        public string $minimumOrderTotal = '',
        public bool $belowMinimum = false,
        public CartDiscountResult $discount = new CartDiscountResult(),
        /** parcel weight in kg (shippable lines) */
        public string $weight = '0',
        /** weight, dimensions and volume of the shippable lines */
        public ?\WapplerSystems\Commerce\Shipping\Shipment $shipment = null,
        /** EU reverse charge: net prices, no VAT, the buyer accounts for it */
        public bool $reverseCharge = false,
        /** check of the entered VAT number: '' (not checked), valid, invalid, unavailable */
        public string $vatIdStatus = '',
    ) {}

    /** Discount of all cart rules as decimal string ("0.00" = none). */
    public function discountTotal(): string
    {
        return $this->discount->total->toDecimalString(2);
    }

    public function getDiscountTotal(): string
    {
        return $this->discountTotal();
    }
}
