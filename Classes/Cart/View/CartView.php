<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Cart\View;

final readonly class CartView
{
    /**
     * @param list<CartLineView> $lines
     * @param list<array{type: string, key: string, arguments: list<string|int>}> $notices
     */
    public function __construct(
        public array $lines,
        /** decimal string, 2 places: sum of the rounded row totals */
        public string $subtotal,
        /** number of pieces */
        public int $itemCount,
        public array $notices,
        /** opaque state id for open browser windows (changes with every change of the cart, "empty" without cart) */
        public string $version = 'empty',
    ) {}

    public function isEmpty(): bool
    {
        return $this->lines === [];
    }

    /** Lines with "price on request": such a cart cannot be ordered, only sent as a quote request. */
    public function hasLinesOnRequest(): bool
    {
        return array_filter($this->lines, static fn(CartLineView $line) => $line->onRequest) !== [];
    }
}
