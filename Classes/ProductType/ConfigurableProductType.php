<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\ProductType;

use WapplerSystems\Commerce\Pricing\PriceCalculator;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Pricing\PriceResult;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\ProductType\Exception\SelectionRequiredException;

/**
 * Parent product; the customer picks a variant (child with parent = this uid) via the variant-axis attributes.
 * Price, stock and SKU belong to the variant, so the price is the variant's price.
 */
final class ConfigurableProductType extends AbstractProductType
{
    public function __construct(PriceCalculator $priceCalculator, private readonly ProductRowRepository $products)
    {
        parent::__construct($priceCalculator);
    }

    public function getIdentifier(): string
    {
        return 'configurable';
    }

    public function hasOwnStock(): bool
    {
        return false;
    }

    public function isDirectlyPurchasable(): bool
    {
        return false;
    }

    /** @param array{variant?: int} $selection */
    public function calculatePrice(array $product, PriceContext $context, array $selection = []): PriceResult
    {
        $variantUid = (int)($selection['variant'] ?? 0);
        $variant = $variantUid > 0 ? $this->products->findByUid($variantUid) : null;
        if ($variant === null || (int)$variant['parent'] !== (int)$product['uid']) {
            throw new SelectionRequiredException(
                sprintf('Configurable product %d needs an available variant (selection "variant"), got %d', (int)$product['uid'], $variantUid),
                1765100030
            );
        }
        return $this->priceCalculator->calculate($variant, $context);
    }
}
