<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Catalog\View;

use TYPO3\CMS\Core\Resource\FileReference;
use WapplerSystems\Commerce\Pricing\DisplayPrice;

/** A product in a listing (also: grouped part, related product). */
final readonly class ProductCard
{
    /** @param list<OptionView> $swatches colour choices of a configurable product */
    public function __construct(
        public int $uid,
        public string $type,
        public string $title,
        public string $sku,
        public ?FileReference $image,
        /** null = no price without a choice (bundle) */
        public ?DisplayPrice $price,
        public bool $inStock,
        public array $swatches = [],
        public int $variantCount = 0,
        /** suggested quantity of a grouped part */
        public string $quantity = '1',
        /** has a stock of its own or through variants: only then "in stock / out of stock" is shown */
        public bool $tracksStock = true,
        /** out of stock, but can be ordered (backorders): "available with delivery time" */
        public bool $backorder = false,
        /** approved reviews: average 1–5 and number (0 = no reviews) */
        public float $ratingAverage = 0.0,
        public int $ratingCount = 0,
        /** "price on request": no price, only a quote request (product field request_only) */
        public bool $onRequest = false,
        /** rich text (RTE) of the product: next to the price / own section on the detail page */
        public string $shortDescription = '',
        public string $description = '',
        /** suggested retail price (2 decimals) when it is above the price shown, else '' */
        public string $msrp = '',
    ) {}

    /** Width of the filled stars in percent (for the star display). */
    public function getRatingPercent(): int
    {
        return (int)round($this->ratingAverage / 5 * 100);
    }
}
