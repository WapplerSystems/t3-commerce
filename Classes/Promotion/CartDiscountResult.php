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
    ) {}
}
