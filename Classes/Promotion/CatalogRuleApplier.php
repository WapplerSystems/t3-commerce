<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Promotion;

use WapplerSystems\Commerce\Pricing\Amount;
use WapplerSystems\Commerce\Pricing\PriceContext;

/**
 * Catalog price rules as one more candidate for the unit price (PriceCalculator): every matching rule, in list order,
 * computes a price from the base price – percent off, amount off, or a fixed price; the cheapest of them is returned.
 * "Stop further rules" ends the evaluation after that rule. Never below zero.
 */
final class CatalogRuleApplier
{
    public function __construct(
        private readonly PriceRuleRepository $rules,
        private readonly ProductFactsProvider $facts,
    ) {}

    /**
     * @param array<string, mixed> $product raw product row
     * @return array{price: Amount, rule: PriceRule}|null
     */
    public function bestPrice(array $product, PriceContext $context, Amount $base): ?array
    {
        $best = null;
        $facts = null;
        foreach ($this->rules->findActive(PriceRule::TYPE_CATALOG) as $rule) {
            if (!$rule->appliesToSite($context->site) || !$rule->appliesToCustomer($context->customerGroups)) {
                continue;
            }
            if ($rule->hasProductConditions() && !$rule->appliesToProduct($facts ??= $this->facts->forProduct($product))) {
                continue;
            }
            $price = match ($rule->actionType) {
                'fixed' => $base->subtract($rule->discount),
                'fixed_price' => $rule->discount,
                default => $base->percentOff($rule->discount->toDecimalString(4)),
            };
            $price = $price->isNegative() ? Amount::zero() : new Amount($price->toDecimalString(2));
            if ($best === null || $price->isLessThan($best['price'])) {
                $best = ['price' => $price, 'rule' => $rule];
            }
            if ($rule->stopFurther) {
                break;
            }
        }
        return $best;
    }
}
