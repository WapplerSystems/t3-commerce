<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Catalog;

/**
 * What a product listing shows. DB-based listing until the Meilisearch index exists: no facets, no price sorting
 * (configurable/grouped prices only exist after calculation), title sorting uses the default-language title.
 */
final readonly class CatalogQuery
{
    public const ORDER_MANUAL = 'manual';
    public const ORDER_TITLE = 'title';
    public const ORDER_NEWEST = 'newest';

    /** @var list<int> */
    public array $storagePids;
    /** @var list<int> */
    public array $categories;
    public string $orderBy;
    public bool $hideSoldOut;

    /**
     * @param list<int> $storagePids folders the products are taken from; empty = all
     * @param list<int> $categories sys_category uids, a product needs at least one of them; empty = no filter
     * @param bool $hideSoldOut leave out products that cannot be bought for lack of stock (no backorders)
     */
    public function __construct(array $storagePids = [], array $categories = [], string $orderBy = self::ORDER_MANUAL, bool $hideSoldOut = false)
    {
        $this->hideSoldOut = $hideSoldOut;
        $this->storagePids = array_values(array_unique(array_filter(array_map(intval(...), $storagePids), static fn(int $p) => $p > 0)));
        $this->categories = array_values(array_unique(array_filter(array_map(intval(...), $categories), static fn(int $c) => $c > 0)));
        $this->orderBy = in_array($orderBy, [self::ORDER_MANUAL, self::ORDER_TITLE, self::ORDER_NEWEST], true) ? $orderBy : self::ORDER_MANUAL;
    }
}
