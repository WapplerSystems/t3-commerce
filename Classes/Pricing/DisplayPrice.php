<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Pricing;

/**
 * Price as shown in listings and as headline on the detail page – not binding, the cart prices again.
 * isFrom = "from" price: the real price depends on a choice (variant, grouped part) and some choices cost more.
 * Decimal strings for templates; the Amounts stay available for calculations.
 */
final readonly class DisplayPrice
{
    public string $price;
    public string $regularPrice;
    public bool $isReduced;

    public function __construct(public Amount $amount, public Amount $regular, public bool $isFrom = false)
    {
        $this->price = $amount->toDecimalString(2);
        $this->regularPrice = $regular->toDecimalString(2);
        $this->isReduced = $amount->isLessThan($regular);
    }

    public static function fromResult(PriceResult $result, bool $isFrom = false): self
    {
        return new self($result->unitPrice, $result->regularPrice, $isFrom);
    }

    /**
     * Cheapest of several prices. "from" if the prices differ or $alwaysFrom (grouped: the parts are bought together).
     *
     * @param list<PriceResult> $results
     */
    public static function lowest(array $results, bool $alwaysFrom = false): ?self
    {
        $lowest = null;
        $differ = false;
        foreach ($results as $result) {
            if ($lowest !== null && $result->unitPrice->compare($lowest->unitPrice) !== 0) {
                $differ = true;
            }
            if ($lowest === null || $result->unitPrice->isLessThan($lowest->unitPrice)) {
                $lowest = $result;
            }
        }
        return $lowest === null ? null : self::fromResult($lowest, $alwaysFrom || $differ);
    }
}
