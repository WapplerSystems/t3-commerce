<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Cart;

/**
 * Quantity limits of a product in the cart (Magento "minimum/maximum qty allowed in shopping cart", "qty increments"):
 * at least min, at most max, in steps of step (a multiple of it). A variant uses its own values, else those of its
 * configurable product. Per cart line, like Magento per quote item.
 */
final class SaleQuantity
{
    /**
     * @param array<string, mixed> $product the bought row (variant or simple)
     * @param array<string, mixed>|null $parent configurable product of a variant
     * @return array{min: int, max: int, step: int} max 0 = only the shop limit
     */
    public static function limits(array $product, ?array $parent = null): array
    {
        $pick = static fn(string $field): int => (int)($product[$field] ?? 0) > 0 ? (int)$product[$field] : (int)($parent[$field] ?? 0);
        $step = max(1, $pick('qty_increments'));
        $min = max(1, $pick('min_sale_qty'));
        // the minimum itself must be a whole step, else no quantity fits both
        $min = (int)(ceil($min / $step) * $step);
        $max = $pick('max_sale_qty');
        return ['min' => $min, 'max' => $max > 0 ? (int)(floor($max / $step) * $step) : 0, 'step' => $step];
    }

    /**
     * The nearest allowed quantity: raised to the minimum and to the next step, lowered to the maximum and to what is
     * available (stock beside other lines). null = no allowed quantity (e.g. stock below the minimum).
     *
     * @param array{min: int, max: int, step: int} $limits
     */
    public static function adjust(int $quantity, array $limits, ?int $available = null, int $shopMax = CartService::MAX_QUANTITY): ?int
    {
        ['min' => $min, 'max' => $max, 'step' => $step] = $limits;
        $upper = min($shopMax, $max > 0 ? $max : $shopMax, $available ?? $shopMax);
        $upper = intdiv($upper, $step) * $step;
        if ($upper < $min) {
            return null;
        }
        $quantity = max($quantity, $min);
        $quantity = (int)(ceil($quantity / $step) * $step);
        return min($quantity, $upper);
    }
}
