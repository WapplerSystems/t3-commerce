<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Store;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Context\Context;
use WapplerSystems\Commerce\Catalog\CatalogQuery;
use WapplerSystems\Commerce\Catalog\CatalogRepository;
use WapplerSystems\Commerce\Checkout\CheckoutCalculator;
use WapplerSystems\Commerce\Pricing\Amount;
use WapplerSystems\Commerce\Pricing\PriceCalculator;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Promotion\PriceRuleRepository;
use WapplerSystems\Commerce\Seo\XmlSitemap\ProductXmlSitemapDataProvider;
use WapplerSystems\Commerce\Store\StoreScope;
use WapplerSystems\Commerce\Tca\SiteItems;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Store scope (sites): product assignment, catalog and cart price rules per site, product XML sitemap filtering,
 * store-specific prices and tier prices, and site items in TCA.
 */
final class StoreTest extends CommerceTestCase
{
    private const SKU_ALL = 'STORE-TEST-ALL';
    private const SKU_MAIN = 'STORE-TEST-MAIN';
    private const SKU_OTHER = 'STORE-TEST-OTHER';

    /**
     * Creates a product based on the demo product DEMO-TASSE-01, overriding the fields that matter for the test.
     * The template row is copied without its uid to keep all column defaults.
     */
    private function createProduct(string $sku, string $sites, array $more = []): int
    {
        $template = $this->row('tx_wscommerce_domain_model_product', ['uid' => $this->productUid('DEMO-TASSE-01')]);
        unset($template['uid']);
        $row = array_merge($template, [
            'sku' => $sku,
            'title' => $sku,
            'slug' => '/' . strtolower($sku),
            'sites' => $sites,
            'tstamp' => time(),
            'crdate' => time(),
            'special_price' => null,
        ], $more);
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product');
        $connection->insert('tx_wscommerce_domain_model_product', $row);
        return (int)$connection->lastInsertId();
    }

    #[Test]
    public function productVisibilityAndStoreScope(): void
    {
        $ctx = $this->get(Context::class);
        $a = $this->createProduct(self::SKU_ALL, '');
        $b = $this->createProduct(self::SKU_MAIN, 'main');
        $o = $this->createProduct(self::SKU_OTHER, 'other,third');
        $catalog = $this->get(CatalogRepository::class);

        $seen = fn() => array_map(fn($uid) => $catalog->findByUid($uid) !== null, [$a, $b, $o]);
        self::assertSame([true, true, true], $seen(), 'no store: all visible');
        self::assertSame([true, true, false], StoreScope::with($ctx, 'main', 0, $seen), 'store main');
        self::assertSame([true, false, true], StoreScope::with($ctx, 'other', 0, $seen), 'store other');
        self::assertSame('', StoreScope::site($ctx), 'aspect restored');

        $templatePid = (int)$this->row('tx_wscommerce_domain_model_product', ['uid' => $a])['pid'];
        $list = fn() => array_map(fn($r) => (int)$r['uid'], $catalog->find(new CatalogQuery([$templatePid]), 1000));
        $inMain = StoreScope::with($ctx, 'main', 0, $list);
        self::assertSame(
            [true, true, false],
            [in_array($a, $inMain, true), in_array($b, $inMain, true), in_array($o, $inMain, true)],
            'listing main has A and B, not O'
        );

        $siteInThird = StoreScope::with($ctx, 'third', 0, fn() => PriceContext::fromContext($ctx)->site);
        self::assertSame('third', $siteInThird, 'PriceContext::fromContext takes the store');
    }

    #[Test]
    public function catalogPriceRuleAppliesOnlyInConfiguredSite(): void
    {
        $a = $this->createProduct(self::SKU_ALL, '');
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_pricerule');
        $templatePid = (int)$this->row('tx_wscommerce_domain_model_product', ['uid' => $a])['pid'];
        $connection->insert('tx_wscommerce_domain_model_pricerule', [
            'pid' => $templatePid,
            'tstamp' => time(),
            'crdate' => time(),
            'title' => 'store test',
            'customer_groups' => '',
            'product_types' => '',
            'skus' => self::SKU_ALL,
            'discount' => '50',
            'action_type' => 'percent',
            'coupon_code' => '',
            'rule_type' => 'catalog',
            'sites' => 'other',
        ]);

        $calc = $this->get(PriceCalculator::class);
        $rowA = $this->row('tx_wscommerce_domain_model_product', ['uid' => $a]);
        $priceIn = fn(string $site) => $calc->calculate($rowA, new PriceContext([], 1, null, $site))->unitPrice->toDecimalString(2);

        self::assertSame('14.50', $priceIn('main'), 'catalog rule not in main');
        self::assertSame('7.25', $priceIn('other'), 'catalog rule in other');
        self::assertSame('7.25', $priceIn(''), 'catalog rule without store (backend) applies');
    }

    #[Test]
    public function cartRuleCouponOnlyInConfiguredSite(): void
    {
        $code = 'STC' . strtoupper(bin2hex(random_bytes(2)));
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_pricerule');
        $connection->insert('tx_wscommerce_domain_model_pricerule', [
            'pid' => self::$demo['folder'],
            'tstamp' => time(),
            'crdate' => time(),
            'title' => 'store test',
            'customer_groups' => '',
            'product_types' => '',
            'skus' => '',
            'discount' => '0',
            'action_type' => 'percent',
            'coupon_code' => $code,
            'rule_type' => 'cart',
            'sites' => 'other',
            'free_shipping' => 1,
        ]);

        // The checkout calculator keeps its cart rules in a private property; the original script accessed it the same way.
        $engine = (fn() => $this->cartRules)->call($this->get(CheckoutCalculator::class));
        $res = fn(string $site) => $engine->apply([], new Amount('10'), $code, [self::$demo['folder']], [], 0, '', $site);

        self::assertSame('invalid', $res('main')->couponError, 'coupon of other store invalid in main');
        self::assertSame(['', true], [$res('other')->couponError, $res('other')->freeShipping], 'coupon valid in other (free shipping)');
    }

    #[Test]
    public function xmlSitemapContainsOnlySiteProducts(): void
    {
        $a = $this->createProduct(self::SKU_ALL, '');
        $b = $this->createProduct(self::SKU_MAIN, 'main');
        $o = $this->createProduct(self::SKU_OTHER, 'other,third');
        // a part of a bundle or grouped product: no page of its own, its detail page answers 404
        $part = $this->createProduct('STORE-TEST-PART', '', ['visibility' => \WapplerSystems\Commerce\Product\Visibility::NOT_INDIVIDUALLY]);

        $request = $this->frontendRequest();
        $provider = new ProductXmlSitemapDataProvider(
            $request,
            'commerce_products',
            ['pid' => (string)self::$demo['folder'], 'url' => ['pageId' => 1]]
        );
        $inSitemap = array_map(fn($item) => (int)$item['data']['uid'], (fn() => $this->items)->call($provider));

        self::assertSame(
            [true, true, false],
            [in_array($a, $inSitemap, true), in_array($b, $inSitemap, true), in_array($o, $inSitemap, true)],
            'sitemap of main: A and B, not O'
        );
        self::assertNotContains($part, $inSitemap, 'not visible individually');
    }

    #[Test]
    public function storePricesOverrideGlobalAndTierPricesPerSite(): void
    {
        $a = $this->createProduct(self::SKU_ALL, '');

        $productConnection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product');
        $productConnection->update('tx_wscommerce_domain_model_product', ['special_price' => '12'], ['uid' => $a]);

        $sitepriceConnection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_siteprice');
        $sitepriceConnection->insert('tx_wscommerce_domain_model_siteprice', [
            'pid' => self::$demo['folder'],
            'product' => $a,
            'site' => 'other',
            'price' => '20',
            'special_price' => null,
            'tstamp' => time(),
            'crdate' => time(),
        ]);

        $tierpriceConnection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_tierprice');
        $tierpriceConnection->insert('tx_wscommerce_domain_model_tierprice', [
            'pid' => self::$demo['folder'],
            'product' => $a,
            'site' => 'other',
            'customer_group' => 0,
            'min_qty' => 5,
            'value' => '15',
            'value_type' => 'fixed',
        ]);
        $tierpriceConnection->insert('tx_wscommerce_domain_model_tierprice', [
            'pid' => self::$demo['folder'],
            'product' => $a,
            'site' => 'main',
            'customer_group' => 0,
            'min_qty' => 5,
            'value' => '10',
            'value_type' => 'discount',
        ]);

        // Reset price rule and site price caches, exactly as the original script did.
        (fn() => $this->cache = [])->call($this->get(PriceRuleRepository::class));
        $calc = $this->get(PriceCalculator::class);
        (fn() => $this->sitePrices)->call($calc)->reset();

        $rowA = $this->row('tx_wscommerce_domain_model_product', ['uid' => $a]);
        $p = fn(string $site, int $qty = 1) => (function () use ($calc, $rowA, $site, $qty) {
            $r = $calc->calculate($rowA, new PriceContext([], $qty, null, $site));
            return [$r->unitPrice->toDecimalString(2), $r->source];
        })();

        self::assertSame(['12.00', 'special'], $p('main'), 'main: global special');
        self::assertSame(['20.00', 'base'], $p('other'), 'other: own price, no special');
        self::assertSame(['12.00', 'special'], $p(''), 'no store: global');
        self::assertSame(['15.00', 'tier'], $p('other', 5), 'other qty 5: own tier');
        self::assertSame(['12.00', 'special'], $p('main', 5), 'main qty 5: 10 % of 14.50 = 13.05 > special 12');
        self::assertSame(['12.00', 'special'], $p('third', 5), 'third qty 5: neither tier');
    }

    #[Test]
    public function siteItemsContainMainStore(): void
    {
        $params = ['items' => []];
        $this->get(SiteItems::class)->addItems($params);
        self::assertTrue(in_array('main', array_column($params['items'], 'value'), true), 'site items contain main');
    }
}