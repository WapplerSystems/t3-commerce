<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Promotion;

/** What rule conditions look at in a product; a variant also carries type, SKU and categories of its parent. */
final readonly class ProductFacts
{
    /**
     * @param list<string> $types
     * @param list<string> $skus upper case
     * @param list<int> $categories
     */
    public function __construct(
        public array $types,
        public array $skus,
        public array $categories,
    ) {}
}
