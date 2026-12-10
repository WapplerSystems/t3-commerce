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
    ) {}
}
