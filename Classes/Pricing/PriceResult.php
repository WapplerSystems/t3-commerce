<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Pricing;

/**
 * Unit price of one product for one PriceContext, plus where it came from. regularPrice is the price before any
 * reduction (for "instead of" display); source names the winning candidate (base, special, tier, or a rule later).
 */
final readonly class PriceResult
{
    public function __construct(
        public Amount $unitPrice,
        public Amount $regularPrice,
        public string $source,
        public string $quantity = '1',
        /** uid of the product the price was taken from (the chosen variant for configurable products) */
        public int $priceProduct = 0,
    ) {}

    public function total(): Amount
    {
        return $this->unitPrice->multiply($this->quantity);
    }

    public function isReduced(): bool
    {
        return $this->unitPrice->isLessThan($this->regularPrice);
    }

    public function with(Amount $unitPrice, string $source): self
    {
        return new self($unitPrice, $this->regularPrice, $source, $this->quantity, $this->priceProduct);
    }
}
