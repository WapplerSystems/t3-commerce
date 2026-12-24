<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Catalog\View;

use WapplerSystems\Commerce\Pricing\DisplayPrice;

final readonly class VariantView
{
    /** @param array<int, AttributeView> $axisValues attribute uid => value of the variant axes */
    public function __construct(
        public int $uid,
        public string $sku,
        public string $title,
        public array $axisValues,
        public ?DisplayPrice $price,
        public bool $inStock,
        /** axis values as one text ("Rot, S") for the variant choice */
        public string $label = '',
        /** out of stock, orderable with delivery time */
        public bool $backorder = false,
        /** first image of the variant (colour variants): the detail page shows it when the variant is chosen */
        public ?\TYPO3\CMS\Core\Resource\FileReference $image = null,
        /** @var list<int> option uids of its axis values – a colour swatch chooses the variant through them */
        public array $optionUids = [],
        /** @var list<\TYPO3\CMS\Core\Resource\FileReference> all images of the variant: its gallery on the detail page */
        public array $images = [],
        /** keeps stock: false for licences, vouchers, courses – no stock line is shown */
        public bool $tracksStock = true,
    ) {}
}
