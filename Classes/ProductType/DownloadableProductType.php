<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\ProductType;

/**
 * Virtual product with files released after payment. Prices of individually purchasable links
 * (downloadablelink.price) are added with the cart, like custom option surcharges.
 */
final class DownloadableProductType extends AbstractProductType
{
    public function getIdentifier(): string
    {
        return 'downloadable';
    }

    public function isShippable(): bool
    {
        return false;
    }

    public function hasOwnStock(): bool
    {
        return false;
    }
}
