<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Promotion;

use WapplerSystems\Commerce\Pricing\Amount;

/** Outcome of the cart rules for one calculation. */
final readonly class CartDiscountResult
{
    /**
     * @param list<array{rule: int, title: string, code: string, amount: string}> $discounts applied rules, amount > 0
     * @param array<int, Amount> $lineDiscounts cart line uid => its share of all discounts (for the tax base)
     * @param ''|'invalid'|'not_applicable'|'used_up' $couponError why an entered code gives nothing
     */
    public function __construct(
        public array $discounts = [],
        public array $lineDiscounts = [],
        public Amount $total = new Amount(0),
        public bool $freeShipping = false,
        public string $couponCode = '',
        public string $couponError = '',
        public ?int $couponRule = null,
        /** generated code (coupon series) that was redeemed, null = none or the rule's single code */
        public ?int $couponId = null,
        /** free shipping for these cart lines only (rule "free shipping for matching items"); empty if $freeShipping */
        public array $freeShippingLines = [],
        /** @var list<string> rules "also on shipping": percents, applied one after the other */
        public array $shippingPercents = [],
        /** rules "also on shipping": fixed amounts the items could not take */
        public Amount $shippingFixed = new Amount(0),
        /** @var list<array{rule: int, title: string, product: int, quantity: int}> free items of the applied rules */
        public array $gifts = [],
    ) {}

    /** Shipping cost after the "also on shipping" rules (percents first, then fixed amounts; never below 0). */
    public function reduceShipping(Amount $cost): Amount
    {
        $value = $cost->toDecimalString(2);
        foreach ($this->shippingPercents as $percent) {
            $value = bcsub($value, bcdiv(bcmul($value, $percent, 6), '100', 6), 6);
        }
        $value = bcsub($value, $this->shippingFixed->toDecimalString(2), 6);
        $reduced = new Amount((new Amount($value))->toDecimalString(2));
        return $reduced->isLessThan(Amount::zero()) ? Amount::zero() : $reduced;
    }

    public function reducesShipping(): bool
    {
        return $this->shippingPercents !== [] || !$this->shippingFixed->isZero();
    }
}
