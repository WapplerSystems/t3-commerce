<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Promotion\Event;

use WapplerSystems\Commerce\Cart\View\CartLineView;
use WapplerSystems\Commerce\Pricing\Amount;
use WapplerSystems\Commerce\Promotion\CartDiscountResult;

/**
 * Result of the cart rules for one calculation: add an own discount, drop one, grant free shipping. A replacement
 * result must be consistent – "lineDiscounts" add up to "total" and no line gets more than its row total; the tax base
 * of each line is reduced by its share.
 */
final class ModifyCartDiscountEvent
{
    /** @param list<CartLineView> $lines */
    public function __construct(
        private CartDiscountResult $result,
        public readonly array $lines,
        public readonly Amount $subtotal,
        public readonly string $couponCode,
        public readonly array $customerGroups,
        public readonly int $feUser,
        public readonly string $email,
    ) {}

    public function getResult(): CartDiscountResult
    {
        return $this->result;
    }

    public function setResult(CartDiscountResult $result): void
    {
        $this->result = $result;
    }
}
