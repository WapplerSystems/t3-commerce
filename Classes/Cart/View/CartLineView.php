<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Cart\View;

use TYPO3\CMS\Core\Resource\FileReference;
use WapplerSystems\Commerce\Catalog\View\AttributeView;

final readonly class CartLineView
{
    /**
     * @param list<AttributeView> $variant chosen variant (axis values) of a configurable product
     * @param list<array{title: string, value: string}> $options custom options
     */
    public function __construct(
        public int $uid,
        /** product page to link to: the configurable parent for a variant */
        public int $linkProduct,
        public string $title,
        public string $sku,
        public ?FileReference $image,
        public array $variant,
        public array $options,
        public int $quantity,
        /** stock limit for the quantity field; 0 = no limit */
        public int $maxQuantity,
        /** decimal strings, 2 places */
        public string $unitPrice,
        public string $regularUnitPrice,
        public bool $isReduced,
        public string $rowTotal,
        /** product that is bought (the variant for configurable products) */
        public int $productUid = 0,
        public int $parentUid = 0,
        public string $productType = '',
        public string $taxClass = 'standard',
        public bool $shippable = true,
        /** downloadable products: bought download links (uids, titles) */
        public array $linkUids = [],
        public array $linkTitles = [],
        /** weight of one piece in kg, decimal string */
        public string $weight = '0',
        /** dimensions of one piece in cm, decimal strings ('0' = unknown) */
        public string $length = '0',
        public string $width = '0',
        public string $height = '0',
        /** price on request: no price, the cart can only be sent as a quote request */
        public bool $onRequest = false,
        /** free item of a cart rule (added automatically, price 0, not editable); the rule's title */
        public bool $gift = false,
        public string $giftRule = '',
        /** quantity steps of the product (input step) */
        public int $quantityStep = 1,
        /**
         * Bundles: the cart item of the bundle, its role ('head' = priced line of a fixed-price bundle, 'part' = a
         * chosen component), title, product (for the link), number of bundles, total of one row of bundles (dynamic:
         * the sum of its parts) and whether this part is the first of its bundle (the cart draws the bundle's head
         * row before it for a dynamic bundle, which has no priced head line).
         */
        public int $bundleItem = 0,
        public string $bundleRole = '',
        public string $bundleTitle = '',
        public int $bundleProduct = 0,
        public int $bundleQty = 0,
        public string $bundleTotal = '',
        public string $bundleUnit = '',
        public bool $bundleFirst = false,
        public bool $bundleFixed = false,
        public string $bundleOption = '',
        public int $bundleMaxQuantity = 0,
        /** @var array<string, list<array{s: int, q: int}>> the bundle's normalized choice (BundleResolver) */
        public array $bundleChoice = [],
    ) {}
}
