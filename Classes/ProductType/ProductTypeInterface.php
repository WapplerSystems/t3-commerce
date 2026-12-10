<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\ProductType;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use WapplerSystems\Commerce\Pricing\DisplayPrice;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Pricing\PriceResult;

/**
 * One product type (Magento: product type model). Implementations are collected by ProductTypeRegistry via the
 * DI tag; a new type (subscription, rental, ...) is a new class plus a TCA "types" entry for its form.
 *
 * Methods for cart, index and order (addToCart, buildIndexDocument, afterOrderPaid) are added together with
 * those subsystems – deliberately not before their data structures exist.
 */
#[AutoconfigureTag(self::TAG)]
interface ProductTypeInterface
{
    public const TAG = 'ws_commerce.product_type';

    /** Value of tx_wscommerce_domain_model_product.product_type */
    public function getIdentifier(): string;

    /** LLL reference */
    public function getLabel(): string;

    /** Needs shipping and has a weight (virtual/downloadable: no). */
    public function isShippable(): bool;

    /** Keeps its own stock (configurable/grouped/bundle: no, the stock of the parts counts). */
    public function hasOwnStock(): bool;

    /** Can be put into the cart as it is (configurable: no, a variant is bought; grouped: no, its parts are). */
    public function isDirectlyPurchasable(): bool;

    /**
     * Unit price for the given selection.
     *
     * @param array<string, mixed> $product raw default-language product row
     * @param array<string, mixed> $selection type specific: configurable ['variant' => uid]
     * @throws Exception\SelectionRequiredException if the price depends on a choice that is missing or invalid
     * @throws Exception\NotPriceableException if the type has no price of its own (grouped)
     */
    public function calculatePrice(array $product, PriceContext $context, array $selection = []): PriceResult;

    /**
     * Price for listings and the detail headline, without a selection: configurable = cheapest available variant,
     * grouped = cheapest part ("from"). null = no price without a choice (bundle), or nothing available to price.
     *
     * @param array<string, mixed> $product raw default-language product row
     */
    public function calculateDisplayPrice(array $product, PriceContext $context): ?DisplayPrice;
}
