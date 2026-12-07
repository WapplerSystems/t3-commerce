<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\ProductType;

use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Pricing\PriceResult;
use WapplerSystems\Commerce\ProductType\Exception\NotPriceableException;

/** A set of independent products (productlink, link_type = grouped); each part becomes its own cart line. */
final class GroupedProductType extends AbstractProductType
{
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
}
