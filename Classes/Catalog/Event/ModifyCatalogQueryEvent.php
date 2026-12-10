<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Catalog\Event;

use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use WapplerSystems\Commerce\Catalog\CatalogQuery;

/**
 * The query of a product listing (count and page) before it runs: add own conditions, e.g. a filter on a static
 * column or a join. Table alias of the products: "p". Ordering and limits are added afterwards.
 */
final readonly class ModifyCatalogQueryEvent
{
    public function __construct(
        public QueryBuilder $queryBuilder,
        public CatalogQuery $query,
    ) {}
}
