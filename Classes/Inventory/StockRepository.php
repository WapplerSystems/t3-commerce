<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Inventory;

use Doctrine\DBAL\ArrayParameterType;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\HiddenRestriction;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\Store\StoreScope;

/**
 * Stock per store – a simplified Magento MSI: "Stock" records (warehouses) are assigned to sites; a product keeps its
 * quantity per stock in stock items (tab "Stock" of the product). A site without a stock uses the quantity on the
 * product itself (the default stock, uid 0). One stock per site: the first in the list that names the site.
 *
 * Rows read for a store get the quantity of that store's stock in "stock" (applyToRows), so availability, cart and
 * index need no further changes; booking and restocking go to the stock the order was placed against
 * (order column inventory_stock). Backorders stay a property of the product.
 */
final class StockRepository
{
    public const STOCK_TABLE = 'tx_wscommerce_domain_model_stock';
    public const ITEM_TABLE = 'tx_wscommerce_domain_model_stockitem';

    /** @var array<string, int>|null site identifier => stock uid */
    private ?array $bySite = null;

    public function __construct(private readonly ConnectionPool $connectionPool) {}

    /** Stock uid of a store; 0 = the default stock (quantity on the product). */
    public function stockForSite(string $site): int
    {
        if ($site === '') {
            return 0;
        }
        if ($this->bySite === null) {
            $this->bySite = [];
            $qb = $this->connectionPool->getQueryBuilderForTable(self::STOCK_TABLE);
            $qb->getRestrictions()->removeAll()->add(new DeletedRestriction())->add(new HiddenRestriction());
            foreach ($qb->select('uid', 'sites')->from(self::STOCK_TABLE)->orderBy('sorting')->addOrderBy('uid')->executeQuery()->fetchAllAssociative() as $row) {
                foreach (StoreScope::parse((string)$row['sites']) as $identifier) {
                    $this->bySite[$identifier] ??= (int)$row['uid'];
                }
            }
        }
        return $this->bySite[$site] ?? 0;
    }

    /**
     * Rows with the quantity of the store's stock in "stock" (a product without a stock item there has 0).
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public function applyToRows(array $rows, string $site): array
    {
        $stock = $this->stockForSite($site);
        if ($stock === 0 || $rows === []) {
            return $rows;
        }
        $quantities = $this->quantities(array_map(static fn(array $row) => (int)$row['uid'], $rows), $stock);
        foreach ($rows as &$row) {
            $row['stock'] = $quantities[(int)$row['uid']] ?? 0;
        }
        return $rows;
    }

    /**
     * @param list<int> $products
     * @return array<int, int> product uid => quantity
     */
    public function quantities(array $products, int $stock): array
    {
        if ($products === []) {
            return [];
        }
        $qb = $this->itemQueryBuilder();
        $result = [];
        foreach ($qb->select('product', 'qty')->from(self::ITEM_TABLE)->where(
            $qb->expr()->in('product', $qb->createNamedParameter(array_values(array_unique($products)), ArrayParameterType::INTEGER)),
            $qb->expr()->eq('stock', $qb->createNamedParameter($stock, Connection::PARAM_INT)),
        )->orderBy('uid')->executeQuery()->fetchAllAssociative() as $row) {
            $result[(int)$row['product']] ??= (int)$row['qty'];
        }
        return $result;
    }

    /**
     * SQL "can be bought as far as the quantity goes" for products in alias $alias (quantity > 0 or backorders).
     */
    public function availableConstraint(QueryBuilder $qb, string $site, string $alias): string
    {
        $stock = $this->stockForSite($site);
        if ($stock === 0) {
            return (string)$qb->expr()->or($qb->expr()->gt($alias . '.stock', 0), $qb->expr()->eq($alias . '.backorders', 1), $qb->expr()->eq($alias . '.manage_stock', 0));
        }
        $sub = $this->itemQueryBuilder();
        $sub->select('si.product')->from(self::ITEM_TABLE, 'si')->where(
            $sub->expr()->eq('si.stock', $qb->createNamedParameter($stock, Connection::PARAM_INT)),
            $sub->expr()->gt('si.qty', 0),
        );
        return (string)$qb->expr()->or($qb->expr()->in($alias . '.uid', $sub->getSQL()), $qb->expr()->eq($alias . '.backorders', 1), $qb->expr()->eq($alias . '.manage_stock', 0));
    }

    /** Does the product keep stock? Off for licences, vouchers, courses: always available, nothing booked or shown. */
    public static function isManaged(array $row): bool
    {
        return (int)($row['manage_stock'] ?? 1) === 1;
    }

    /**
     * Of these products the ones that keep no stock (manage_stock = 0).
     *
     * @param list<int> $products
     * @return list<int>
     */
    public function unmanaged(array $products): array
    {
        $products = array_values(array_unique(array_filter(array_map('intval', $products))));
        if ($products === []) {
            return [];
        }
        $qb = $this->connectionPool->getQueryBuilderForTable(ProductRowRepository::TABLE);
        $qb->getRestrictions()->removeAll();
        return array_map('intval', $qb->select('uid')->from(ProductRowRepository::TABLE)->where(
            $qb->expr()->in('uid', $qb->createNamedParameter($products, ArrayParameterType::INTEGER)),
            $qb->expr()->eq('manage_stock', 0),
        )->executeQuery()->fetchFirstColumn());
    }

    /**
     * Takes $quantity off the stock; with backorders it may go below 0. Inside the caller's transaction.
     *
     * @return int|null remaining quantity, null = not enough (nothing booked)
     */
    public function book(Connection $connection, int $product, int $quantity, int $stock): ?int
    {
        if ($stock === 0) {
            $booked = $connection->executeStatement(
                'UPDATE ' . ProductRowRepository::TABLE . ' SET stock = stock - ? WHERE uid = ? AND (stock >= ? OR backorders = 1)',
                [$quantity, $product, $quantity],
                [Connection::PARAM_INT, Connection::PARAM_INT, Connection::PARAM_INT]
            );
            return $booked === 0 ? null : (int)$connection->executeQuery('SELECT stock FROM ' . ProductRowRepository::TABLE . ' WHERE uid = ?', [$product], [Connection::PARAM_INT])->fetchOne();
        }
        $backorders = (int)$connection->executeQuery('SELECT backorders FROM ' . ProductRowRepository::TABLE . ' WHERE uid = ?', [$product], [Connection::PARAM_INT])->fetchOne();
        $item = $this->lockItem($connection, $product, $stock);
        if ($item === null) {
            if ($backorders !== 1) {
                return null;
            }
            $this->insertItem($connection, $product, $stock, -$quantity);
            return -$quantity;
        }
        if ((int)$item['qty'] < $quantity && $backorders !== 1) {
            return null;
        }
        $connection->executeStatement('UPDATE ' . self::ITEM_TABLE . ' SET qty = qty - ? WHERE uid = ?', [$quantity, (int)$item['uid']], [Connection::PARAM_INT, Connection::PARAM_INT]);
        return (int)$item['qty'] - $quantity;
    }

    /** Puts $quantity back (cancel, credit memo with restock). Inside the caller's transaction. */
    public function restock(Connection $connection, int $product, int $quantity, int $stock): void
    {
        if ($stock === 0) {
            $connection->executeStatement('UPDATE ' . ProductRowRepository::TABLE . ' SET stock = stock + ? WHERE uid = ?', [$quantity, $product], [Connection::PARAM_INT, Connection::PARAM_INT]);
            return;
        }
        $item = $this->lockItem($connection, $product, $stock);
        if ($item === null) {
            $this->insertItem($connection, $product, $stock, $quantity);
            return;
        }
        $connection->executeStatement('UPDATE ' . self::ITEM_TABLE . ' SET qty = qty + ? WHERE uid = ?', [$quantity, (int)$item['uid']], [Connection::PARAM_INT, Connection::PARAM_INT]);
    }

    /**
     * Sets the quantity (absolute, an ERP's count) or changes it by $delta. Inside the caller's transaction.
     *
     * @return int the new quantity
     */
    public function set(Connection $connection, int $product, int $stock, ?int $quantity, int $delta = 0): int
    {
        if ($stock === 0) {
            $connection->executeStatement(
                $quantity !== null
                    ? 'UPDATE ' . ProductRowRepository::TABLE . ' SET stock = ? WHERE uid = ?'
                    : 'UPDATE ' . ProductRowRepository::TABLE . ' SET stock = stock + ? WHERE uid = ?',
                [$quantity ?? $delta, $product],
                [Connection::PARAM_INT, Connection::PARAM_INT]
            );
            return (int)$connection->executeQuery('SELECT stock FROM ' . ProductRowRepository::TABLE . ' WHERE uid = ?', [$product], [Connection::PARAM_INT])->fetchOne();
        }
        $item = $this->lockItem($connection, $product, $stock);
        $new = $quantity ?? (($item['qty'] ?? 0) + $delta);
        if ($item === null) {
            $this->insertItem($connection, $product, $stock, $new);
        } else {
            $connection->executeStatement('UPDATE ' . self::ITEM_TABLE . ' SET qty = ?, tstamp = ? WHERE uid = ?', [$new, time(), $item['uid']], [Connection::PARAM_INT, Connection::PARAM_INT, Connection::PARAM_INT]);
        }
        return $new;
    }

    public function reset(): void
    {
        $this->bySite = null;
    }

    /** @return array{uid: int, qty: int}|null */
    private function lockItem(Connection $connection, int $product, int $stock): ?array
    {
        $lock = $connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\SQLitePlatform ? '' : ' FOR UPDATE';
        $row = $connection->executeQuery(
            'SELECT uid, qty FROM ' . self::ITEM_TABLE . ' WHERE product = ? AND stock = ? AND deleted = 0 ORDER BY uid' . $lock,
            [$product, $stock],
            [Connection::PARAM_INT, Connection::PARAM_INT]
        )->fetchAssociative();
        return $row === false ? null : ['uid' => (int)$row['uid'], 'qty' => (int)$row['qty']];
    }

    private function insertItem(Connection $connection, int $product, int $stock, int $qty): void
    {
        $pid = (int)$connection->executeQuery('SELECT pid FROM ' . ProductRowRepository::TABLE . ' WHERE uid = ?', [$product], [Connection::PARAM_INT])->fetchOne();
        $connection->insert(self::ITEM_TABLE, ['pid' => $pid, 'product' => $product, 'stock' => $stock, 'qty' => $qty, 'tstamp' => time(), 'crdate' => time()]);
    }

    private function itemQueryBuilder(): QueryBuilder
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::ITEM_TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        return $qb;
    }
}
