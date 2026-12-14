<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Promotion;

use WapplerSystems\Commerce\Cart\View\CartLineView;
use WapplerSystems\Commerce\Pricing\Amount;
use WapplerSystems\Commerce\Product\ProductRowRepository;

/**
 * Cart price rules (concept 6a, stage 1). In list order, every rule that matches the customer group, the minimum
 * subtotal and – with a coupon code – the entered code gives a discount on the lines that match its product conditions
 * (all lines without conditions): percent of those lines, or a fixed amount spread over them, capped by "max. discount"
 * and by what is left of the lines. "Free shipping" is a flag for the shipping cost. "Stop further rules" ends the run.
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
    ) {}

    /**
     * @param list<CartLineView> $lines
     * @param list<int> $storagePids
     * @param list<int> $customerGroups
     */
    public function apply(array $lines, Amount $subtotal, string $couponCode, array $storagePids, array $customerGroups, int $feUser = 0, string $email = '', string $site = ''): CartDiscountResult
    {
        $couponCode = self::normalizeCode($couponCode);
        $remaining = [];
        foreach ($lines as $line) {
            $remaining[$line->uid] = new Amount($line->rowTotal);
        }
        $discounts = [];
        $lineDiscounts = [];
        $total = Amount::zero();
        $freeShipping = false;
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
            $matching = array_values(array_filter($lines, fn(CartLineView $line) => !$rule->hasProductConditions() || $rule->appliesToProduct($this->lineFacts($line))));
            if ($matching === [] && !$rule->freeShipping) {
                continue;
            }
            if ($rule->requiresCode() && !$this->hasUsesLeft($rule, $rule->generatedCodes ? $generated : null, $feUser, $email)) {
                $couponError = 'used_up';
                continue;
            }

            $base = Amount::zero();
            foreach ($matching as $line) {
                $base = $base->add($remaining[$line->uid]);
            }
            $amount = match ($rule->actionType) {
                'fixed' => $rule->discount,
                default => new Amount($base->multiply(bcdiv($rule->discount->toDecimalString(4), '100', 10))->toDecimalString(2)),
            };
            if ($rule->maxDiscount !== null && $rule->maxDiscount->isLessThan($amount)) {
                $amount = $rule->maxDiscount;
            }
            if ($base->isLessThan($amount)) {
                $amount = $base;
            }
            $amount = new Amount($amount->toDecimalString(2));

            if (!$amount->isZero()) {
                foreach ($this->spread($amount, $matching, $remaining) as $lineUid => $share) {
                    $remaining[$lineUid] = $remaining[$lineUid]->subtract($share);
                    $lineDiscounts[$lineUid] = ($lineDiscounts[$lineUid] ?? Amount::zero())->add($share);
                }
                $total = $total->add($amount);
                $discounts[] = ['rule' => $rule->uid, 'title' => $rule->title, 'code' => $rule->generatedCodes ? $couponCode : $rule->couponCode, 'amount' => $amount->toDecimalString(2)];
            }
            $freeShipping = $freeShipping || $rule->freeShipping;
            if ($rule->requiresCode() && (!$amount->isZero() || $rule->freeShipping)) {
                $couponRule = $rule->uid;
                $couponId = $rule->generatedCodes ? $generated['uid'] : null;
                $couponError = '';
            }
            if ($rule->stopFurther) {
                break;
            }
        }
        $result = new CartDiscountResult($discounts, $lineDiscounts, $total, $freeShipping, $couponRule !== null ? $couponCode : '', $couponError, $couponRule, $couponId);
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
     * Amount over the lines in proportion to what is left of each, in cents; the remainder cents go to the largest
     * fractions. The sum is exact.
     *
     * @param list<CartLineView> $lines
     * @param array<int, Amount> $remaining
     * @return array<int, Amount>
     */
    private function spread(Amount $amount, array $lines, array $remaining): array
    {
        $base = '0';
        foreach ($lines as $line) {
            $base = bcadd($base, $remaining[$line->uid]->toDecimalString(2), 2);
        }
        if (bccomp($base, '0', 2) <= 0) {
            return [];
        }
        $cents = (int)bcmul($amount->toDecimalString(2), '100', 0);
        $shares = [];
        $fractions = [];
        $given = 0;
        foreach ($lines as $line) {
            $exact = bcdiv(bcmul((string)$cents, $remaining[$line->uid]->toDecimalString(2), 10), $base, 10);
            $floor = (int)bcadd($exact, '0', 0);
            $shares[$line->uid] = $floor;
            $fractions[$line->uid] = bcsub($exact, (string)$floor, 10);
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
