<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Promotion;

use Doctrine\DBAL\ArrayParameterType;
use TYPO3\CMS\Core\Database\ConnectionPool;
use WapplerSystems\Commerce\Product\ProductRowRepository;

/**
 * Type, SKU and categories of a product for the rule conditions. A variant has no categories of its own: it counts
 * with its parent's type, SKU and categories as well (a rule on "jackets" also reduces the black jacket in M).
 */
final class ProductFactsProvider
{
    /** @var array<int, ProductFacts> */
    private array $cache = [];

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly ProductRowRepository $products,
    ) {}

    /** @param array<string, mixed> $product raw product row */
    public function forProduct(array $product): ProductFacts
    {
        $uid = (int)$product['uid'];
        if (isset($this->cache[$uid])) {
            return $this->cache[$uid];
        }
        $rows = [$product];
        if ((int)($product['parent'] ?? 0) > 0 && ($parent = $this->products->findByUid((int)$product['parent'], false)) !== null) {
            $rows[] = $parent;
        }
        return $this->cache[$uid] = new ProductFacts(
            array_values(array_unique(array_map(static fn(array $row) => (string)$row['product_type'], $rows))),
            array_values(array_unique(array_filter(array_map(static fn(array $row) => strtoupper(trim((string)$row['sku'])), $rows)))),
            $this->categories(array_map(static fn(array $row) => (int)$row['uid'], $rows)),
        );
    }

    /**
     * Facts of the variants of one product at once (product page): one category query instead of two per variant.
     *
     * @param array<string, mixed> $parent raw row of the configurable product
     * @param list<array<string, mixed>> $variants raw rows of its variants
     */
    public function primeVariants(array $parent, array $variants): void
    {
        $variants = array_values(array_filter($variants, fn(array $v) => !isset($this->cache[(int)$v['uid']])));
        if ($variants === []) {
            return;
        }
        $qb = $this->connectionPool->getQueryBuilderForTable('sys_category_record_mm');
        $rows = $qb->select('uid_local', 'uid_foreign')->from('sys_category_record_mm')
            ->where(
                $qb->expr()->eq('tablenames', $qb->createNamedParameter(ProductRowRepository::TABLE)),
                $qb->expr()->eq('fieldname', $qb->createNamedParameter('categories')),
                $qb->expr()->in('uid_foreign', $qb->createNamedParameter([(int)$parent['uid'], ...array_map(static fn(array $v) => (int)$v['uid'], $variants)], ArrayParameterType::INTEGER)),
            )
            ->executeQuery()->fetchAllAssociative();
        $categories = [];
        foreach ($rows as $row) {
            $categories[(int)$row['uid_foreign']][] = (int)$row['uid_local'];
        }
        foreach ($variants as $variant) {
            $own = [$variant, $parent];
            $this->cache[(int)$variant['uid']] = new ProductFacts(
                array_values(array_unique(array_map(static fn(array $row) => (string)$row['product_type'], $own))),
                array_values(array_unique(array_filter(array_map(static fn(array $row) => strtoupper(trim((string)$row['sku'])), $own)))),
                array_values(array_unique([...$categories[(int)$variant['uid']] ?? [], ...$categories[(int)$parent['uid']] ?? []])),
            );
        }
    }

    /**
     * @param list<int> $products
     * @return list<int>
     */
    private function categories(array $products): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable('sys_category_record_mm');
        return array_values(array_unique(array_map('intval', $qb->select('uid_local')->from('sys_category_record_mm')
            ->where(
                $qb->expr()->eq('tablenames', $qb->createNamedParameter(ProductRowRepository::TABLE)),
                $qb->expr()->eq('fieldname', $qb->createNamedParameter('categories')),
                $qb->expr()->in('uid_foreign', $qb->createNamedParameter($products, ArrayParameterType::INTEGER)),
            )
            ->executeQuery()->fetchFirstColumn())));
    }
}
