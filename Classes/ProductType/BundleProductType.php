<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\ProductType;

use WapplerSystems\Commerce\Pricing\DisplayPrice;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Pricing\PriceResult;
use WapplerSystems\Commerce\ProductType\Exception\NotPriceableException;

/**
 * Package of options with selections; price dynamic (sum of the chosen products) or fixed (own price plus selection
 * surcharges) – see BundleResolver. The cart prices a bundle with the customer's choice (CartService); without a
 * choice there is only the "from" price.
 */
final class BundleProductType extends AbstractProductType
{
    /**
     * The resolver comes as a closure: it needs the catalog, and the catalog needs the type registry with this type –
     * built on first use, the container has no cycle.
     */
    public function __construct(
        \WapplerSystems\Commerce\Pricing\PriceCalculator $priceCalculator,
        #[\Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure(\WapplerSystems\Commerce\Cart\BundleResolver::class)]
        private readonly \Closure $resolver,
    ) {
        parent::__construct($priceCalculator);
    }

    private function resolver(): \WapplerSystems\Commerce\Cart\BundleResolver
    {
        return ($this->resolver)();
    }

    public function getIdentifier(): string
    {
        return 'bundle';
    }

    public function hasOwnStock(): bool
    {
        return false;
    }

    /** Needs the customer's selection per option, like a configurable product needs a variant. */
    public function isDirectlyPurchasable(): bool
    {
        return false;
    }

    /** @param array<string, list<array{s: int, q: int}>> $selection normalized choice (BundleResolver) */
    public function calculatePrice(array $product, PriceContext $context, array $selection = []): PriceResult
    {
        if ($selection === []) {
            throw new NotPriceableException('A bundle is priced with a selection', 1765100032);
        }
        $price = $this->resolver()->price($product, $this->resolver()->parts((int)$product['uid'], $selection), $context, (int)$context->quantity);
        return new PriceResult($price['unit'], $price['regular'], $price['unit']->isLessThan($price['regular']) ? 'special' : 'base', $context->quantity, (int)$product['uid']);
    }

    /** "from": the cheapest choice of the required options (BundleResolver::lowestPrice). */
    public function calculateDisplayPrice(array $product, PriceContext $context): ?DisplayPrice
    {
        $price = $this->resolver()->lowestPrice($product, $context);
        return $price === null ? null : new DisplayPrice($price['unit'], $price['regular'], true);
    }
}
