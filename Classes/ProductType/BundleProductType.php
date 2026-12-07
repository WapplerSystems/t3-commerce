<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\ProductType;

use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Pricing\PriceResult;
use WapplerSystems\Commerce\ProductType\Exception\NotPriceableException;

/**
 * Package of options with selections; price dynamic (sum of the chosen selections) or fixed (own price plus
 * selection surcharges). Stage 2 – registered so the type is known everywhere, pricing follows with the cart.
 */
final class BundleProductType extends AbstractProductType
{
    public function getIdentifier(): string
    {
        return 'bundle';
    }

    public function hasOwnStock(): bool
    {
        return false;
    }

    public function calculatePrice(array $product, PriceContext $context, array $selection = []): PriceResult
    {
        throw new NotPriceableException('Bundle pricing is not implemented yet (stage 2)', 1765100032);
    }
}
