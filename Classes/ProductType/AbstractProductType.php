<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\ProductType;

use WapplerSystems\Commerce\Pricing\DisplayPrice;
use WapplerSystems\Commerce\Pricing\PriceCalculator;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Pricing\PriceResult;

/** Types with their own price: the product row is priced directly. */
abstract class AbstractProductType implements ProductTypeInterface
{
    protected const LL = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:product.product_type.';

    public function __construct(protected readonly PriceCalculator $priceCalculator) {}

    public function getLabel(): string
    {
        return self::LL . $this->getIdentifier();
    }

    public function isShippable(): bool
    {
        return true;
    }

    public function hasOwnStock(): bool
    {
        return true;
    }

    public function isDirectlyPurchasable(): bool
    {
        return true;
    }

    public function calculatePrice(array $product, PriceContext $context, array $selection = []): PriceResult
    {
        return $this->priceCalculator->calculate($product, $context);
    }

    public function calculateDisplayPrice(array $product, PriceContext $context): ?DisplayPrice
    {
        return DisplayPrice::fromResult($this->calculatePrice($product, $context));
    }
}
