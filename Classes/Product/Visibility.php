<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Product;

/**
 * Where a product appears (Magento's "visibility", same values): in listings, in the search, both, or nowhere on its
 * own – e.g. the parts of a bundle or a grouped product, which are sold through it but have no page.
 * Variants of configurable products are not affected: they never appear on their own.
 */
final class Visibility
{
    public const NOT_INDIVIDUALLY = 1;
    public const CATALOG = 2;
    public const SEARCH = 3;
    public const CATALOG_AND_SEARCH = 4;

    /** @return list<int> */
    public static function inCatalog(): array
    {
        return [self::CATALOG, self::CATALOG_AND_SEARCH];
    }

    /** @return list<int> */
    public static function inSearch(): array
    {
        return [self::SEARCH, self::CATALOG_AND_SEARCH];
    }

    /** Magento's labels ("Catalog, Search", "Not Visible Individually") or numbers → value; unknown → both. */
    public static function fromMagento(string $value): int
    {
        $value = strtolower(trim($value));
        return match (true) {
            in_array($value, ['1', 'not visible individually'], true) => self::NOT_INDIVIDUALLY,
            in_array($value, ['2', 'catalog'], true) => self::CATALOG,
            in_array($value, ['3', 'search'], true) => self::SEARCH,
            default => self::CATALOG_AND_SEARCH,
        };
    }
}
