<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Pricing\PriceIndex;

use Doctrine\DBAL\ArrayParameterType;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use WapplerSystems\Commerce\Catalog\CatalogRepository;
use WapplerSystems\Commerce\Catalog\ProductViewFactory;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Pricing\PriceGroups;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\Promotion\PriceRuleRepository;
use WapplerSystems\Commerce\Store\StoreScope;
use WapplerSystems\Commerce\Store\StoreSites;

/**
 * Computes the price index (Magento: catalog_product_index_price): for every listable product, store and customer
 * group the card values as the live calculation would show them now – so a listing reads one row per product instead
 * of pricing every variant on every request.
 *
 * Kept current by ReindexPricesHandler (product changes, immediately), and by wscommerce:price:index (scheduler, every
 * minute): rows whose valid_until passed and listable products without rows (new ones, after a global change).
 */
final readonly class PriceIndexer
{
    public function __construct(
        private ConnectionPool $connectionPool,
        private CatalogRepository $catalog,
        private ProductViewFactory $views,
        private PriceIndexRepository $index,
        private PriceGroups $priceGroups,
        private StoreSites $stores,
        private Context $context,
    ) {}

    /**
     * Recomputes these products (variants count for their parent).
     *
     * @param list<int> $uids
     * @return int products written
     */
    public function reindex(array $uids): int
    {
        $products = $this->topLevel($uids);
        if ($products === []) {
            return 0;
        }
        $now = (int)$this->context->getPropertyFromAspect('date', 'timestamp');
        $groups = $this->priceGroups->all();
        $validUntil = $this->validUntil($products, $now);
        $rows = [];
        // what a visitor sees: backend requests and the CLI include hidden and scheduled records
        $visibility = $this->context->getAspect('visibility');
        $this->context->setAspect('visibility', new \TYPO3\CMS\Core\Context\VisibilityAspect());
        try {
            foreach ($this->stores->all() as $site) {
                $identifier = $site->getIdentifier();
                StoreScope::with($this->context, $identifier, 0, function () use ($products, $groups, $identifier, $now, $validUntil, &$rows): void {
                    $listed = $this->catalog->findByUids($products);
                    foreach ($groups as $group) {
                        $context = new PriceContext($group > 0 ? [$group] : [], '1', $this->context->getPropertyFromAspect('date', 'full'), $identifier);
                        foreach ($this->views->cards($listed, $context, true) as $card) {
                            $rows[$card->uid][] = [
                                'site' => $identifier,
                                'customer_group' => $group,
                                'has_price' => (int)($card->price !== null),
                                'price' => $card->price?->amount->toDecimalString(4) ?? '0',
                                'regular' => $card->price?->regular->toDecimalString(4) ?? '0',
                                'is_from' => (int)($card->price?->isFrom ?? false),
                                'in_stock' => (int)$card->inStock,
                                'backorder' => (int)$card->backorder,
                                'variant_count' => $card->variantCount,
                                'swatches' => implode(',', array_map(static fn($option) => $option->uid, $card->swatches)),
                                'valid_until' => $validUntil[$card->uid] ?? 0,
                                'tstamp' => $now,
                            ];
                        }
                    }
                });
            }
        } finally {
            $this->context->setAspect('visibility', $visibility);
        }
        foreach ($products as $product) {
            // a product no store lists (hidden, ended, not in any store) has no rows
            $this->index->replace($product, $rows[$product] ?? []);
        }
        return count($products);
    }

    /**
     * Listable products without rows (new, or after a global change emptied the index); at most $limit.
     *
     * @return int products written
     */
    public function fillMissing(int $limit = 500): int
    {
        $indexed = array_flip($this->index->indexedProducts());
        $missing = array_values(array_filter($this->listable(), static fn(int $uid) => !isset($indexed[$uid])));
        $count = 0;
        foreach (array_chunk(array_slice($missing, 0, $limit), 100) as $chunk) {
            $count += $this->reindex($chunk);
        }
        return $count;
    }

    /** @return list<int> products whose rows ran out (valid_until reached) */
    public function due(int $limit = 500): array
    {
        return $this->index->due((int)$this->context->getPropertyFromAspect('date', 'timestamp'), $limit);
    }

    /** Rebuilds everything (in portions). @return int products */
    public function rebuild(): int
    {
        $this->index->invalidate(null);
        $count = 0;
        foreach (array_chunk($this->listable(), 200) as $chunk) {
            $count += $this->reindex($chunk);
        }
        return $count;
    }

    /** @return list<int> top-level products (not deleted) */
    private function listable(): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(ProductRowRepository::TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        return array_map('intval', $qb->select('uid')->from(ProductRowRepository::TABLE)
            ->where($qb->expr()->eq('parent', 0), $qb->expr()->in('sys_language_uid', [0, -1]))
            ->orderBy('uid')->executeQuery()->fetchFirstColumn());
    }

    /** @return list<int> the parents of variants, the products themselves otherwise */
    private function topLevel(array $uids): array
    {
        $uids = array_values(array_unique(array_filter(array_map('intval', $uids))));
        if ($uids === []) {
            return [];
        }
        $qb = $this->connectionPool->getQueryBuilderForTable(ProductRowRepository::TABLE);
        $qb->getRestrictions()->removeAll();
        $rows = $qb->select('uid', 'parent')->from(ProductRowRepository::TABLE)
            ->where($qb->expr()->in('uid', $qb->createNamedParameter($uids, ArrayParameterType::INTEGER)))
            ->executeQuery()->fetchAllAssociative();
        $result = [];
        foreach ($rows as $row) {
            $result[] = (int)$row['parent'] > 0 ? (int)$row['parent'] : (int)$row['uid'];
        }
        return array_values(array_unique($result));
    }

    /**
     * Per product the next moment its card changes by time: special price from / to and start / end time of the
     * product and its variants, start / end of catalog rules (they may apply to any product).
     *
     * @param list<int> $products
     * @return array<int, int> product => timestamp (missing = none ahead)
     */
    private function validUntil(array $products, int $now): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(ProductRowRepository::TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $rows = $qb->select('uid', 'parent', 'special_from', 'special_to', 'starttime', 'endtime')->from(ProductRowRepository::TABLE)
            ->where($qb->expr()->or(
                $qb->expr()->in('uid', $qb->createNamedParameter($products, ArrayParameterType::INTEGER)),
                $qb->expr()->in('parent', $qb->createNamedParameter($products, ArrayParameterType::INTEGER)),
            ))
            ->executeQuery()->fetchAllAssociative();
        $rq = $this->connectionPool->getQueryBuilderForTable(PriceRuleRepository::TABLE);
        $rq->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $ruleTimes = $rq->select('starttime', 'endtime')->from(PriceRuleRepository::TABLE)
            ->where($rq->expr()->eq('rule_type', $rq->createNamedParameter('catalog')))
            ->executeQuery()->fetchAllAssociative();
        $global = 0;
        foreach ($ruleTimes as $rule) {
            $global = self::earliest($global, [(int)$rule['starttime'], (int)$rule['endtime']], $now);
        }
        $result = [];
        foreach ($rows as $row) {
            $product = (int)$row['parent'] > 0 ? (int)$row['parent'] : (int)$row['uid'];
            $result[$product] = self::earliest($result[$product] ?? $global, [(int)$row['special_from'], (int)$row['special_to'], (int)$row['starttime'], (int)$row['endtime']], $now);
        }
        return array_filter($result);
    }

    private static function earliest(int $current, array $times, int $now): int
    {
        foreach ($times as $time) {
            if ($time > $now && ($current === 0 || $time < $current)) {
                $current = $time;
            }
        }
        return $current;
    }
}
