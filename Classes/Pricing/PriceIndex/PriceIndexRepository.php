<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Pricing\PriceIndex;

use Doctrine\DBAL\ArrayParameterType;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * Rows of the price index (table tx_wscommerce_price_index). Reading: prime() loads the rows of a whole listing in
 * one query, find() answers from that. A row is only used while it is valid (valid_until in the future or 0).
 */
final class PriceIndexRepository
{
    public const TABLE = 'tx_wscommerce_price_index';

    /** @var array<int, array<string, mixed>> product => best row of the primed site / groups */
    private array $primed = [];

    public function __construct(private readonly ConnectionPool $connectionPool) {}

    /**
     * Rows of these products for the store and the customer's groups: per product the cheapest of its groups
     * (0 always counts – a group without own prices pays the guest price).
     *
     * @param list<int> $products
     * @param list<int> $groups
     */
    public function prime(array $products, string $site, array $groups, int $now): void
    {
        $products = array_values(array_unique(array_filter(array_map('intval', $products))));
        $this->primed = [];
        if ($products === []) {
            return;
        }
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $rows = $qb->select('*')->from(self::TABLE)
            ->where(
                $qb->expr()->in('product', $qb->createNamedParameter($products, ArrayParameterType::INTEGER)),
                $qb->expr()->eq('site', $qb->createNamedParameter($site)),
                $qb->expr()->in('customer_group', $qb->createNamedParameter([0, ...$groups], ArrayParameterType::INTEGER)),
                $qb->expr()->or($qb->expr()->eq('valid_until', 0), $qb->expr()->gt('valid_until', $qb->createNamedParameter($now, Connection::PARAM_INT))),
            )
            ->executeQuery()->fetchAllAssociative();
        foreach ($rows as $row) {
            $uid = (int)$row['product'];
            $current = $this->primed[$uid] ?? null;
            if ($current === null || ((int)$row['has_price'] === 1 && ((int)$current['has_price'] === 0 || bccomp((string)$row['price'], (string)$current['price'], 4) < 0))) {
                $this->primed[$uid] = $row;
            }
        }
    }

    /** The primed row of a product, null = not indexed (compute live). */
    public function find(int $product): ?array
    {
        return $this->primed[$product] ?? null;
    }

    /** @param list<array<string, mixed>> $rows complete rows of one product (all stores and groups) */
    public function replace(int $product, array $rows): void
    {
        $connection = $this->connectionPool->getConnectionForTable(self::TABLE);
        $connection->transactional(static function (Connection $connection) use ($product, $rows): void {
            $connection->delete(self::TABLE, ['product' => $product]);
            foreach ($rows as $row) {
                $connection->insert(self::TABLE, ['product' => $product] + $row);
            }
        });
    }

    /** Removes the rows of these products (null = all): listings compute live until they are indexed again. */
    public function invalidate(?array $products): void
    {
        $connection = $this->connectionPool->getConnectionForTable(self::TABLE);
        if ($products === null) {
            $connection->truncate(self::TABLE);
        } elseif ($products !== []) {
            // variants are indexed with their parent
            $uids = array_values(array_unique(array_map('intval', $products)));
            $connection->executeStatement(
                'DELETE FROM ' . self::TABLE . ' WHERE product IN (?) OR product IN (SELECT parent FROM tx_wscommerce_domain_model_product WHERE uid IN (?) AND parent > 0)',
                [$uids, $uids],
                [ArrayParameterType::INTEGER, ArrayParameterType::INTEGER]
            );
        }
        $this->primed = [];
    }

    /** Products whose rows ran out (valid_until reached). @return list<int> */
    public function due(int $now, int $limit): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        return array_map('intval', $qb->selectLiteral('DISTINCT ' . $qb->quoteIdentifier('product'))->from(self::TABLE)
            ->where($qb->expr()->gt('valid_until', 0), $qb->expr()->lte('valid_until', $qb->createNamedParameter($now, Connection::PARAM_INT)))
            ->setMaxResults($limit)->executeQuery()->fetchFirstColumn());
    }

    /** @return list<int> indexed products */
    public function indexedProducts(): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        return array_map('intval', $qb->selectLiteral('DISTINCT ' . $qb->quoteIdentifier('product'))->from(self::TABLE)->executeQuery()->fetchFirstColumn());
    }

    public function reset(): void
    {
        $this->primed = [];
    }
}
