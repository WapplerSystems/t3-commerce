<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Promotion;

use WapplerSystems\Commerce\Pricing\Amount;

/** One active price rule with its conditions, prepared for matching. */
final readonly class PriceRule
{
    public const TYPE_CATALOG = 'catalog';
    public const TYPE_CART = 'cart';
    public const GUEST = -1;
    public const FREE_SHIPPING_ALL = 1;
    public const FREE_SHIPPING_MATCHING = 2;
    public const ACTION_PERCENT = 'percent';
    public const ACTION_FIXED = 'fixed';
    public const ACTION_FIXED_ITEM = 'fixed_item';
    public const ACTION_BUY_X_GET_Y = 'buy_x_get_y';

    /**
     * @param list<int> $customerGroups empty = everybody, -1 = not logged in
     * @param list<int> $categories empty = all products
     * @param list<string> $productTypes
     * @param list<string> $skus upper case
     * @param list<string> $sites site identifiers, empty = all
     */
    public function __construct(
        public int $uid,
        public string $type,
        public string $title,
        public bool $stopFurther,
        public array $customerGroups,
        public array $categories,
        public array $productTypes,
        public array $skus,
        public ?Amount $minSubtotal,
        public string $actionType,
        public Amount $discount,
        public ?Amount $maxDiscount,
        public bool $freeShipping,
        public string $couponCode,
        public int $usesTotal,
        public int $usesPerCustomer,
        public int $timesUsed,
        public array $sites = [],
        /** coupon series: the rule accepts its generated codes instead of $couponCode */
        public bool $generatedCodes = false,
        /** cart condition tree (ConditionTree), null = always */
        public ?array $conditions = null,
        /** items that get the discount (ConditionTree, product leaves), null = all items */
        public ?array $actions = null,
        public int $discountStep = 0,
        public int $discountQty = 0,
        /** free shipping only for the items that get the discount (the rest of the shipment is charged) */
        public bool $freeShippingMatching = false,
        /** percent / fixed cart amount also on the shipping cost */
        public bool $applyToShipping = false,
        /** free item while the rule applies (product/variant uid, 0 = none) */
        public int $giftProduct = 0,
        public int $giftQty = 1,
    ) {}

    /** @param list<int> $categories */
    public static function fromRow(array $row, array $categories): self
    {
        $decimal = static fn($value): ?Amount => $value === null || $value === '' ? null : new Amount((string)$value);
        return new self(
            (int)$row['uid'],
            (string)$row['rule_type'],
            (string)$row['title'],
            (bool)$row['stop_further'],
            array_values(array_filter(array_map('intval', explode(',', (string)$row['customer_groups'])), static fn(int $g) => $g !== 0)),
            $categories,
            array_values(array_filter(array_map('trim', explode(',', (string)$row['product_types'])))),
            array_values(array_unique(array_filter(array_map(static fn(string $s) => strtoupper(trim($s)), preg_split('/[\r\n,]+/', (string)$row['skus']) ?: [])))),
            $decimal($row['min_subtotal'] ?? null),
            (string)$row['action_type'],
            $decimal($row['discount']) ?? Amount::zero(),
            ($max = $decimal($row['max_discount'] ?? null)) !== null && !$max->isZero() ? $max : null,
            (int)$row['free_shipping'] === self::FREE_SHIPPING_ALL,
            strtoupper(trim((string)$row['coupon_code'])),
            (int)$row['uses_total'],
            (int)$row['uses_per_customer'],
            (int)$row['times_used'],
            \WapplerSystems\Commerce\Store\StoreScope::parse($row['sites'] ?? ''),
            (bool)($row['generated_codes'] ?? false),
            Condition\ConditionTree::normalize($row['conditions'] ?? null, Condition\ConditionTree::MODE_CART),
            Condition\ConditionTree::normalize($row['actions'] ?? null, Condition\ConditionTree::MODE_ACTIONS),
            (int)($row['discount_step'] ?? 0),
            (int)($row['discount_qty'] ?? 0),
            (int)$row['free_shipping'] === self::FREE_SHIPPING_MATCHING,
            (bool)($row['apply_to_shipping'] ?? false),
            (int)($row['gift_product'] ?? 0),
            max(1, (int)($row['gift_qty'] ?? 1)),
        );
    }

    /** A coupon rule: applies only with its code (or one of its generated codes). */
    public function requiresCode(): bool
    {
        return $this->generatedCodes || $this->couponCode !== '';
    }

    /** Store condition: no sites = all; no current store ('' – backend, CLI) = applies. */
    public function appliesToSite(string $site): bool
    {
        return \WapplerSystems\Commerce\Store\StoreScope::applies($this->sites, $site);
    }

    /** @param list<int> $groups groups of the customer, empty = not logged in */
    public function appliesToCustomer(array $groups): bool
    {
        if ($this->customerGroups === []) {
            return true;
        }
        if ($groups === []) {
            return in_array(self::GUEST, $this->customerGroups, true);
        }
        return array_intersect($groups, $this->customerGroups) !== [];
    }

    /** Product conditions. $product: type, sku, categories – each also of the parent for a variant. */
    public function appliesToProduct(ProductFacts $product): bool
    {
        return ($this->categories === [] || array_intersect($this->categories, $product->categories) !== [])
            && ($this->productTypes === [] || array_intersect($this->productTypes, $product->types) !== [])
            && ($this->skus === [] || array_intersect($this->skus, $product->skus) !== []);
    }

    public function hasProductConditions(): bool
    {
        return $this->categories !== [] || $this->productTypes !== [] || $this->skus !== [] || $this->actions !== null;
    }

    /**
     * Pieces of a line the discount counts: at most "max. pieces", in whole steps of "every X pieces". For "buy X get Y"
     * the free pieces: of every X + Y pieces, Y are free.
     */
    public function discountedPieces(int $quantity): int
    {
        if ($this->actionType === self::ACTION_BUY_X_GET_Y) {
            $get = (int)$this->discount->toDecimalString(0);
            $buy = max(1, $this->discountStep);
            $free = $get > 0 ? intdiv($quantity, $buy + $get) * $get : 0;
            return $this->discountQty > 0 ? min($free, $this->discountQty) : $free;
        }
        $pieces = $this->discountQty > 0 ? min($quantity, $this->discountQty) : $quantity;
        return $this->discountStep > 1 ? intdiv($pieces, $this->discountStep) * $this->discountStep : $pieces;
    }
}
