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
     */
    public function __construct(
        public ProductCard $product,
        public array $images,
        public array $groups,
        public array $axes,
        public array $variants,
        public array $parts,
        public array $links,
    ) {}
}
