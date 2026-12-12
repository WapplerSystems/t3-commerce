<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Report;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use WapplerSystems\Commerce\Inventory\StockRepository;
use WapplerSystems\Commerce\Order\OrderRepository;
use WapplerSystems\Commerce\ProductType\ProductTypeRegistry;

/**
 * Reports besides sales (Magento: Reports > Products > Low Stock, Reports > Marketing > Abandoned Carts).
 *
 * lowStock(): products with own stock at or below a threshold, with the stock of the store (inventory per store) and
 * how long it lasts at the sales of the last 30 days. abandonedCarts(): carts that were not ordered (an order removes
 * its cart) and untouched for an hour – how many, with which products, at today's list prices.
 */
final readonly class InventoryReport
{
    private const PRODUCT = 'tx_wscommerce_domain_model_product';
    private const CART = 'tx_wscommerce_cart';
    private const CART_ITEM = 'tx_wscommerce_cart_item';

    public function __construct(
        private ConnectionPool $connectionPool,
        private StockRepository $stocks,
        private ProductTypeRegistry $types,
    ) {}

    /**
     * @param list<int> $storagePids product folders of the store
     * @return list<array{uid: int, sku: string, title: string, stock: int, backorders: bool, hidden: bool, sold30: int, days: ?int}>
     */
    public function lowStock(array $storagePids, string $site, int $orderFolder, int $threshold, int $now, int $limit = 100): array
    {
        if ($storagePids === []) {
            return [];
        }
        $withStock = array_values(array_filter(array_keys($this->types->all()), fn(string $t) => $this->types->get($t)->hasOwnStock()));
        $qb = $this->connectionPool->getQueryBuilderForTable(self::PRODUCT);
        $qb->getRestrictions()->removeAll();
        $rows = $qb->select('uid', 'sku', 'title', 'stock', 'backorders', 'hidden')->from(self::PRODUCT)->where(
            $qb->expr()->in('pid', $qb->createNamedParameter($storagePids, Connection::PARAM_INT_ARRAY)),
            $qb->expr()->in('product_type', $qb->createNamedParameter($withStock, Connection::PARAM_STR_ARRAY)),
            $qb->expr()->eq('sys_language_uid', 0),
            $qb->expr()->eq('deleted', 0),
        )->executeQuery()->fetchAllAssociative();
        // the store's own inventory (stock per store) instead of the default stock
        $rows = array_values(array_filter($this->stocks->applyToRows($rows, $site), static fn(array $r) => (int)$r['stock'] <= $threshold));
        usort($rows, static fn(array $a, array $b) => [(int)$a['stock'], (string)$a['sku']] <=> [(int)$b['stock'], (string)$b['sku']]);
        $rows = array_slice($rows, 0, $limit);
        $sold = $this->soldSince(array_map(static fn(array $r) => (int)$r['uid'], $rows), $orderFolder, $now - 30 * 86400);
        return array_map(static function (array $r) use ($sold): array {
            $sold30 = $sold[(int)$r['uid']] ?? 0;
            return [
                'uid' => (int)$r['uid'],
                'sku' => (string)$r['sku'],
                'title' => (string)$r['title'],
                'stock' => (int)$r['stock'],
                'backorders' => (bool)$r['backorders'],
                'hidden' => (bool)$r['hidden'],
                'sold30' => $sold30,
                // days the stock lasts at the pace of the last 30 days; null = nothing sold
                'days' => $sold30 > 0 ? (int)floor(max(0, (int)$r['stock']) / ($sold30 / 30)) : null,
            ];
        }, $rows);
    }

    /**
     * @return array{carts: int, customers: int, withReminder: int, reminded: int, pieces: int, value: string, products: list<array{uid: int, sku: string, title: string, carts: int, pieces: int}>}
     */
    public function abandonedCarts(string $site, int $from, int $to, int $now): array
    {
        $until = min($to, $now - 3600);
        $connection = $this->connectionPool->getConnectionForTable(self::CART);
        $carts = $connection->executeQuery(
            'SELECT c.uid, c.fe_user, c.reminder_consent_at, c.reminded_at FROM ' . self::CART . ' c'
            . ' WHERE c.site = ? AND c.tstamp >= ? AND c.tstamp < ? AND EXISTS (SELECT 1 FROM ' . self::CART_ITEM . ' i WHERE i.cart = c.uid)',
            [$site, $from, $until],
            [Connection::PARAM_STR, Connection::PARAM_INT, Connection::PARAM_INT]
        )->fetchAllAssociative();
        $result = [
            'carts' => count($carts),
            'customers' => count(array_filter($carts, static fn(array $c) => (int)$c['fe_user'] > 0)),
            'withReminder' => count(array_filter($carts, static fn(array $c) => (int)$c['reminder_consent_at'] > 0)),
            'reminded' => count(array_filter($carts, static fn(array $c) => (int)$c['reminded_at'] > 0)),
            'pieces' => 0,
            'value' => '0.00',
            'products' => [],
        ];
        if ($carts === []) {
            return $result;
        }
        $items = $connection->executeQuery(
            'SELECT i.cart, i.product, i.quantity, p.sku, COALESCE(p.title, i.title) AS title, p.price FROM ' . self::CART_ITEM . ' i'
            . ' LEFT JOIN ' . self::PRODUCT . ' p ON p.uid = i.product WHERE i.cart IN (?)',
            [array_map(static fn(array $c) => (int)$c['uid'], $carts)],
            [Connection::PARAM_INT_ARRAY]
        )->fetchAllAssociative();
        $products = [];
        foreach ($items as $item) {
            $result['pieces'] += (int)$item['quantity'];
            $result['value'] = bcadd($result['value'], bcmul((string)($item['price'] ?? '0'), (string)$item['quantity'], 4), 2);
            $uid = (int)$item['product'];
            $products[$uid] ??= ['uid' => $uid, 'sku' => (string)($item['sku'] ?? ''), 'title' => (string)($item['title'] ?? ''), 'carts' => [], 'pieces' => 0];
            $products[$uid]['carts'][(int)$item['cart']] = true;
            $products[$uid]['pieces'] += (int)$item['quantity'];
        }
        $products = array_map(static fn(array $p) => ['carts' => count($p['carts'])] + $p, array_values($products));
        usort($products, static fn(array $a, array $b) => [$b['carts'], $b['pieces']] <=> [$a['carts'], $a['pieces']]);
        $result['products'] = array_slice($products, 0, 20);
        return $result;
    }

    /** @param list<int> $products @return array<int, int> pieces sold since $since (not canceled) */
    private function soldSince(array $products, int $orderFolder, int $since): array
    {
        if ($products === []) {
            return [];
        }
        $rows = $this->connectionPool->getConnectionForTable(OrderRepository::ITEM_TABLE)->executeQuery(
            'SELECT i.product, SUM(i.quantity) AS sold FROM ' . OrderRepository::ITEM_TABLE . ' i JOIN ' . OrderRepository::TABLE . ' o ON o.uid = i.order_uid'
            . ' WHERE i.product IN (?) AND o.pid = ? AND o.crdate >= ? AND o.status <> ? AND o.deleted = 0 GROUP BY i.product',
            [$products, $orderFolder, $since, 'canceled'],
            [Connection::PARAM_INT_ARRAY, Connection::PARAM_INT, Connection::PARAM_INT, Connection::PARAM_STR]
        )->fetchAllAssociative();
        return array_map('intval', array_column($rows, 'sold', 'product'));
    }
}
