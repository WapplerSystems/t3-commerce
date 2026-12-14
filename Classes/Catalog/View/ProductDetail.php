<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Catalog\View;

use TYPO3\CMS\Core\Resource\FileReference;

final readonly class ProductDetail
{
    /**
     * @param list<FileReference> $images
     * @param list<AttributeGroupView> $groups attribute groups of the set that have values
     * @param list<array{uid: int, label: string}> $axes variant axes, column heads of the variant table
     * @param list<VariantView> $variants
     * @param list<ProductCard> $parts grouped parts with suggested quantity
     * @param array{related: list<ProductCard>, upsell: list<ProductCard>, crosssell: list<ProductCard>} $links
     * @param list<array<string, mixed>> $customOptions option rows with "values", for the add-to-cart form
     */
    public function __construct(
        public ProductCard $product,
        public array $images,
        public array $groups,
        public array $axes,
        public array $variants,
        public array $parts,
        public array $links,
        public array $customOptions = [],
        /** can be put into the cart from the detail page (bundle: not yet) */
        public bool $purchasable = false,
        /** downloadable: link rows with "optional" and "sampleUrl" */
        public array $downloadLinks = [],
        /** @var array{min: int, max: int, step: int} quantity limits for the quantity field (SaleQuantity) */
        public array $quantityLimits = ['min' => 1, 'max' => 0, 'step' => 1],
        /** bundle: options with their selections for the choice on the detail page */
        public array $bundleOptions = [],
        /** bundle: price type and the bundle's own price per piece (fixed price; dynamic: 0) for the live price */
        public string $bundlePriceType = '',
        public string $bundleBase = '0.00',
    ) {}
}
