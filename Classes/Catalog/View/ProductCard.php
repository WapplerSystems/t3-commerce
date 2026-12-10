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
    ) {}
}
