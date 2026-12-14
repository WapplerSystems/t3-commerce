<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Inventory;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Context\Context;
use WapplerSystems\Commerce\Catalog\CatalogQuery;
use WapplerSystems\Commerce\Catalog\CatalogRepository;
use WapplerSystems\Commerce\Inventory\StockRepository;
use WapplerSystems\Commerce\Store\StoreScope;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Multi-source inventory: StockRepository resolves the store stock by site, applies store quantities
 * to product rows, books and restocks items with/without backorders, falls back to the product stock
 * for stock id 0, and the catalog "hide sold out" filter respects the current store scope.
 */
final class MultiSourceInventoryTest extends CommerceTestCase
{
    #[Test]
    public function stockForSiteAndApplyToRows(): void
    {
        $template = $this->productTemplate();
        $a = $this->createProduct($template, 'MSI-TEST-A', 0);
        $b = $this->createProduct($template, 'MSI-TEST-B', 1);
        $z = $this->createProduct($template, 'MSI-TEST-Z', 0);

        $stock = $this->createStock($template, 'MSI test', 'msi-store', 1);
        $stock2 = $this->createStock($template, 'MSI test 2', 'msi-store,msi-other', 2);
        $this->createStockItem($template, $a, $stock, 2);

        $repo = new StockRepository($this->getConnectionPool());

        $this->assertSame(
            [$stock, $stock2, 0, 0],
            [
                $repo->stockForSite('msi-store'),
                $repo->stockForSite('msi-other'),
                $repo->stockForSite('main'),
                $repo->stockForSite(''),
            ],
            'first stock naming the site wins'
        );

        $qb = $this->getConnectionPool()->getQueryBuilderForTable('tx_wscommerce_domain_model_product');
        $rows = $qb->select('*')->from('tx_wscommerce_domain_model_product')
            ->where($qb->expr()->in('uid', [$a, $b, $z]))
            ->orderBy('uid')
            ->executeQuery()->fetchAllAssociative();

        $rows = $repo->applyToRows($rows, 'msi-store');
        $this->assertSame(
            [2, 0, 0],
            array_map(static fn(array $r) => (int)$r['stock'], $rows),
            'rows get the store quantity (missing item = 0)'
        );
    }

    #[Test]
    public function bookingRulesAndRestock(): void
    {
        $template = $this->productTemplate();
        $a = $this->createProduct($template, 'MSI-TEST-A', 0);
        $b = $this->createProduct($template, 'MSI-TEST-B', 1);
        $z = $this->createProduct($template, 'MSI-TEST-Z', 0);

        $stock = $this->createStock($template, 'MSI test', 'msi-store', 1);
        $this->createStockItem($template, $a, $stock, 2);

        $orderConnection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order');
        $productConnection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product');
        $repo = new StockRepository($this->getConnectionPool());

        $this->assertSame(null, $repo->book($orderConnection, $a, 3, $stock), 'book 3 of 2 without backorders: refused');
        $this->assertSame(0, $repo->book($orderConnection, $a, 2, $stock), 'book 2 of 2');
        $this->assertSame(-2, $repo->book($orderConnection, $b, 2, $stock), 'book without item, backorders: item created negative');
        $this->assertSame(null, $repo->book($orderConnection, $z, 1, $stock), 'book without item, no backorders: refused');

        $repo->restock($orderConnection, $z, 4, $stock);
        $this->assertSame([$z => 4], $repo->quantities([$z], $stock), 'restock without item creates it');

        $repo->restock($orderConnection, $b, 2, $stock);
        $this->assertSame([$b => 0], $repo->quantities([$b], $stock), 'restock back to 0');

        $bookResult = $repo->book($orderConnection, $a, 5, 0);
        $productStock = (int)$productConnection->select(['stock'], 'tx_wscommerce_domain_model_product', ['uid' => $a])->fetchOne();
        $this->assertSame([45, 45], [$bookResult, $productStock], 'default stock path (0) books on the product');
    }

    #[Test]
    public function catalogHideSoldOutByStoreStock(): void
    {
        $template = $this->productTemplate();
        $a = $this->createProduct($template, 'MSI-TEST-A', 0);
        $b = $this->createProduct($template, 'MSI-TEST-B', 1);
        $z = $this->createProduct($template, 'MSI-TEST-Z', 0);

        $stock = $this->createStock($template, 'MSI test', 'msi-store', 1);
        $this->createStockItem($template, $a, $stock, 2);

        $orderConnection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order');
        $repo = new StockRepository($this->getConnectionPool());

        // Build the store quantities from the script: A sold out, B backordered to 0, Z restocked to 4.
        $repo->book($orderConnection, $a, 2, $stock);
        $repo->book($orderConnection, $b, 2, $stock);
        $repo->restock($orderConnection, $b, 2, $stock);
        $repo->restock($orderConnection, $z, 4, $stock);

        $catalog = $this->get(CatalogRepository::class);
        // the stock assignment of the stores is cached per request
        (fn() => $this->stocks)->call($catalog)->reset();

        // the catalog reads the store from the shared context, StoreScope must set it there
        $context = $this->get(Context::class);

        $listed = StoreScope::with(
            $context,
            'msi-store',
            0,
            fn() => array_map(static fn($r) => (int)$r['uid'], $catalog->find(new CatalogQuery([(int)$template['pid']], [], 'manual', true), 1000))
        );
        $this->assertSame(
            [false, true, true],
            [in_array($a, $listed, true), in_array($b, $listed, true), in_array($z, $listed, true)],
            'hide sold out by store stock'
        );

        $listedMain = StoreScope::with(
            $context,
            'main',
            0,
            fn() => array_map(static fn($r) => (int)$r['uid'], $catalog->find(new CatalogQuery([(int)$template['pid']], [], 'manual', true), 1000))
        );
        $this->assertSame(true, in_array($a, $listedMain, true), 'other store uses the product quantity');
    }

    private function productTemplate(): array
    {
        $template = $this->row('tx_wscommerce_domain_model_product', ['sku' => 'DEMO-TASSE-01', 'deleted' => 0, 'sys_language_uid' => 0]);
        self::assertIsArray($template);
        return $template;
    }

    private function createProduct(array $template, string $sku, int $backorders): int
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product');
        $row = $template;
        unset($row['uid']);

        $row = array_merge($row, [
            'sku' => $sku,
            'title' => $sku,
            'slug' => '/' . strtolower($sku),
            'stock' => 50,
            'backorders' => $backorders,
            'sites' => '',
        ]);

        $connection->insert('tx_wscommerce_domain_model_product', $row);
        return (int)$connection->lastInsertId();
    }

    private function createStock(array $template, string $title, string $sites, int $sorting): int
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_stock');
        $connection->insert('tx_wscommerce_domain_model_stock', [
            'pid' => $template['pid'],
            'title' => $title,
            'sites' => $sites,
            'sorting' => $sorting,
        ]);
        return (int)$connection->lastInsertId();
    }

    private function createStockItem(array $template, int $productUid, int $stockUid, int $qty): void
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_stockitem');
        $connection->insert('tx_wscommerce_domain_model_stockitem', [
            'pid' => $template['pid'],
            'product' => $productUid,
            'stock' => $stockUid,
            'qty' => $qty,
        ]);
    }
}