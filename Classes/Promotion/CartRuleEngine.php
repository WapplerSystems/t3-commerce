<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Promotion;

use WapplerSystems\Commerce\Cart\View\CartLineView;
use WapplerSystems\Commerce\Pricing\Amount;
use WapplerSystems\Commerce\Product\ProductRowRepository;

/**
 * Cart price rules (concept 6a). In list order, every rule that matches the customer group, the minimum subtotal, its
 * condition tree (ConditionTree: cart values, items found in the cart, sums of matching items – AND/OR, nested) and –
 * with a coupon code – the entered code gives a discount on the lines that match its product conditions and its
 * "actions" tree (all lines without them). Actions: percent of those lines, a fixed amount spread over them, an amount
 * per piece, or "buy X get Y" (Y of every X + Y pieces free); "every X pieces" and "max. pieces" limit the pieces that
 * count. Capped by "max. discount" and by what is left of the lines. Free shipping: for the whole shipment, or only for
 * the matching items (the rest is charged). "Stop further rules" ends the run.
 *
 * Every discount is spread over its lines in proportion to their value (cents by largest remainder), so the tax base
 * of each line – and with it the tax per rate – shrinks exactly by the discount (prices incl. or excl. tax alike).
 * A coupon rule has either one code or a series of generated codes (CouponGenerator), each with its own usage limit
 * on top of the rule's limits. Only one coupon code per order. Usage limits are checked here for the display and again, under a row lock, when the
 * order is placed (CouponUsageService).
 */
final class CartRuleEngine
{
    public function __construct(
        private readonly PriceRuleRepository $rules,
        private readonly ProductFactsProvider $facts,
        private readonly ProductRowRepository $products,
        private readonly \Psr\EventDispatcher\EventDispatcherInterface $eventDispatcher,
        private readonly Condition\ConditionEvaluator $conditions,
    ) {}

    /**
     * @param list<CartLineView> $lines
     * @param list<int> $storagePids
     * @param list<int> $customerGroups
     */
    public function apply(array $lines, Amount $subtotal, string $couponCode, array $storagePids, array $customerGroups, int $feUser = 0, string $email = '', string $site = '', ?Condition\CartRuleContext $context = null): CartDiscountResult
    {
        $context = ($context ?? new Condition\CartRuleContext())->withCustomer($feUser, $email, $site);
        $couponCode = self::normalizeCode($couponCode);
        $remaining = [];
        foreach ($lines as $line) {
            $remaining[$line->uid] = new Amount($line->rowTotal);
        }
        $discounts = [];
        $lineDiscounts = [];
        $total = Amount::zero();
        $freeShipping = false;
        $freeShippingLines = [];
        $shippingPercents = [];
        $shippingFixed = Amount::zero();
        $gifts = [];
        $couponRule = null;
        $couponError = $couponCode !== '' ? 'invalid' : '';
        $generated = $this->rules->findGeneratedCoupon($couponCode);
        $couponId = null;

        foreach ($this->rules->findActive(PriceRule::TYPE_CART, $storagePids) as $rule) {
            if (!$rule->appliesToSite($site)) {
                continue; // a coupon of another store is "invalid" here, not "not applicable"
            }
            if ($rule->requiresCode()) {
                $matches = $rule->generatedCodes
                    ? $generated !== null && $generated['rule'] === $rule->uid
                    : $rule->couponCode === $couponCode;
                if (!$matches) {
                    continue;
                }
                $couponError = 'not_applicable';
            }
            if (!$rule->appliesToCustomer($customerGroups)
                || ($rule->minSubtotal !== null && $subtotal->isLessThan($rule->minSubtotal))) {
                continue;
            }
            if (!$this->conditions->matchesCart($rule->conditions, $lines, $subtotal, $context)) {
                continue;
            }
            $legacy = $rule->categories !== [] || $rule->productTypes !== [] || $rule->skus !== [];
            $matching = array_values(array_filter($lines, fn(CartLineView $line) => (!$legacy || $rule->appliesToProduct($this->lineFacts($line)))
                && $this->conditions->matchesLine($rule->actions, $line)));
            $toShipping = $rule->applyToShipping && in_array($rule->actionType, [PriceRule::ACTION_PERCENT, PriceRule::ACTION_FIXED], true);
            if ($matching === [] && !$rule->freeShipping && !$toShipping && $rule->giftProduct === 0) {
                continue;
            }
            if ($rule->requiresCode() && !$this->hasUsesLeft($rule, $rule->generatedCodes ? $generated : null, $feUser, $email)) {
                $couponError = 'used_up';
                continue;
            }

            // what each matching line offers to this rule: its remaining value for the pieces that count
            // ("every X pieces", "max. pieces", the free pieces of "buy X get Y"); "amount per piece" at most that
            $weights = [];
            $base = Amount::zero();
            foreach ($matching as $line) {
                $pieces = $line->quantity > 0 ? $rule->discountedPieces($line->quantity) : 0;
                if ($pieces <= 0) {
                    continue;
                }
                $weight = new Amount(bcdiv(bcmul($remaining[$line->uid]->toDecimalString(2), (string)$pieces, 4), (string)$line->quantity, 2));
                if ($rule->actionType === PriceRule::ACTION_FIXED_ITEM) {
                    $perPieces = new Amount(bcmul($rule->discount->toDecimalString(2), (string)$pieces, 2));
                    $weight = $perPieces->isLessThan($weight) ? $perPieces : $weight;
                }
                if (!$weight->isZero()) {
                    $weights[$line->uid] = $weight;
                    $base = $base->add($weight);
                }
            }
            $amount = match ($rule->actionType) {
                PriceRule::ACTION_FIXED => $rule->discount,
                PriceRule::ACTION_FIXED_ITEM, PriceRule::ACTION_BUY_X_GET_Y => $base,
                default => new Amount($base->multiply(bcdiv($rule->discount->toDecimalString(4), '100', 10))->toDecimalString(2)),
            };
            if ($rule->maxDiscount !== null && $rule->maxDiscount->isLessThan($amount)) {
                $amount = $rule->maxDiscount;
            }
            $intended = $amount;
            if ($base->isLessThan($amount)) {
                $amount = $base;
            }
            $amount = new Amount($amount->toDecimalString(2));
            // "also on shipping": percent reduces the shipping cost by the same percent, a fixed amount gives what the
            // items could not take (Magento "apply to shipping amount")
            $shippingShare = false;
            if ($toShipping) {
                if ($rule->actionType === PriceRule::ACTION_PERCENT && !$rule->discount->isZero()) {
                    $shippingPercents[] = $rule->discount->toDecimalString(4);
                    $shippingShare = true;
                } elseif ($amount->isLessThan($intended)) {
                    $shippingFixed = $shippingFixed->add($intended->subtract($amount));
                    $shippingShare = true;
                }
            }

            if (!$amount->isZero()) {
                foreach ($this->spread($amount, $weights) as $lineUid => $share) {
                    $remaining[$lineUid] = $remaining[$lineUid]->subtract($share);
                    $lineDiscounts[$lineUid] = ($lineDiscounts[$lineUid] ?? Amount::zero())->add($share);
                }
                $total = $total->add($amount);
                $discounts[] = ['rule' => $rule->uid, 'title' => $rule->title, 'code' => $rule->generatedCodes ? $couponCode : $rule->couponCode, 'amount' => $amount->toDecimalString(2)];
            }
            $freeShipping = $freeShipping || $rule->freeShipping;
            if ($rule->giftProduct > 0) {
                $gifts[] = ['rule' => $rule->uid, 'title' => $rule->title, 'product' => $rule->giftProduct, 'quantity' => $rule->giftQty];
            }
            if ($rule->freeShippingMatching) {
                foreach ($matching as $line) {
                    $freeShippingLines[$line->uid] = $line->uid;
                }
            }
            if ($rule->requiresCode() && (!$amount->isZero() || $rule->freeShipping || $shippingShare || $rule->giftProduct > 0 || ($rule->freeShippingMatching && $matching !== []))) {
                $couponRule = $rule->uid;
                $couponId = $rule->generatedCodes ? $generated['uid'] : null;
                $couponError = '';
            }
            if ($rule->stopFurther) {
                break;
            }
        }
        $result = new CartDiscountResult($discounts, $lineDiscounts, $total, $freeShipping, $couponRule !== null ? $couponCode : '', $couponError, $couponRule, $couponId, $freeShipping ? [] : array_values($freeShippingLines), $shippingPercents, new Amount($shippingFixed->toDecimalString(2)), $gifts);
        return $this->eventDispatcher->dispatch(
            new Event\ModifyCartDiscountEvent($result, $lines, $subtotal, $couponCode, $customerGroups, $feUser, $email)
        )->getResult();
    }

    public static function normalizeCode(string $code): string
    {
        return mb_substr(strtoupper(trim($code)), 0, 64);
    }

    /** @param array{uid: int, rule: int, uses_total: int}|null $generated the generated code, if the rule uses a series */
    private function hasUsesLeft(PriceRule $rule, ?array $generated, int $feUser, string $email): bool
    {
        if ($generated !== null && $generated['uses_total'] > 0 && $this->rules->countCouponUsages($generated['uid']) >= $generated['uses_total']) {
            return false;
        }
        if ($rule->usesTotal > 0 && $this->rules->countUsages($rule->uid) >= $rule->usesTotal) {
            return false;
        }
        return $rule->usesPerCustomer === 0 || ($feUser === 0 && $email === '')
            || $this->rules->countUsages($rule->uid, $feUser, $email) < $rule->usesPerCustomer;
    }

    /**
     * Amount over the lines in proportion to their weights (what each line offers to the rule), in cents; the remainder
     * cents go to the largest fractions. The sum is exact, no line gets more than its weight (amount <= sum of weights).
     *
     * @param array<int, Amount> $weights line uid => weight
     * @return array<int, Amount>
     */
    private function spread(Amount $amount, array $weights): array
    {
        $base = '0';
        foreach ($weights as $weight) {
            $base = bcadd($base, $weight->toDecimalString(2), 2);
        }
        if (bccomp($base, '0', 2) <= 0) {
            return [];
        }
        $cents = (int)bcmul($amount->toDecimalString(2), '100', 0);
        $shares = [];
        $fractions = [];
        $given = 0;
        foreach ($weights as $uid => $weight) {
            $exact = bcdiv(bcmul((string)$cents, $weight->toDecimalString(2), 10), $base, 10);
            $floor = (int)bcadd($exact, '0', 0);
            $shares[$uid] = $floor;
            $fractions[$uid] = bcsub($exact, (string)$floor, 10);
            $given += $floor;
        }
        arsort($fractions, SORT_NUMERIC);
        foreach (array_keys($fractions) as $uid) {
            if ($given >= $cents) {
                break;
            }
            $shares[$uid]++;
            $given++;
        }
        return array_map(static fn(int $c) => new Amount(bcdiv((string)$c, '100', 2)), $shares);
    }

    private function lineFacts(CartLineView $line): ProductFacts
    {
        $row = $this->products->findByUid($line->productUid, false) ?? ['uid' => $line->productUid, 'parent' => $line->parentUid, 'product_type' => $line->productType, 'sku' => $line->sku];
        return $this->facts->forProduct($row);
    }
}
