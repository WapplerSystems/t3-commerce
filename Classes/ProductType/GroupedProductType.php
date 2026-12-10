<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\ProductType;

use WapplerSystems\Commerce\Pricing\DisplayPrice;
use WapplerSystems\Commerce\Pricing\PriceCalculator;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Pricing\PriceResult;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\ProductType\Exception\NotPriceableException;

/** A set of independent products (productlink, link_type = grouped); each part becomes its own cart line. */
final class GroupedProductType extends AbstractProductType
{
    public function __construct(PriceCalculator $priceCalculator, private readonly ProductRowRepository $products)
    {
        parent::__construct($priceCalculator);
    }

    public function getIdentifier(): string
    {
        return 'grouped';
    }

    public function hasOwnStock(): bool
    {
        return false;
    }

    public function isDirectlyPurchasable(): bool
    {
        return false;
    }

    public function calculatePrice(array $product, PriceContext $context, array $selection = []): PriceResult
    {
        throw new NotPriceableException(sprintf('Grouped product %d has no price of its own; price its parts', (int)$product['uid']), 1765100031);
    }

    /** Cheapest available part, always "from": the customer picks parts and quantities. Parts are simple/virtual (Magento rule). */
    public function calculateDisplayPrice(array $product, PriceContext $context): ?DisplayPrice
    {
        return DisplayPrice::lowest(array_map(
            fn(array $part) => $this->priceCalculator->calculate($part, $context),
            $this->products->findLinked((int)$product['uid'], 'grouped')
        ), true);
    }
}
