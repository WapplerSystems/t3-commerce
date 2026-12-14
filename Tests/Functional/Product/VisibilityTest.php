<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Product;

use PHPUnit\Framework\Attributes\Test;
use WapplerSystems\Commerce\Cart\CartService;
use WapplerSystems\Commerce\Cart\CartSession;
use WapplerSystems\Commerce\Catalog\CatalogQuery;
use WapplerSystems\Commerce\Catalog\CatalogRepository;
use WapplerSystems\Commerce\Product\Visibility;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/** Visibility: listings show catalog products only; parts "not visible individually" are still sold through their bundle. */
final class VisibilityTest extends CommerceTestCase
{
    private function setVisibility(string $sku, int $visibility): void
    {
        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product')
            ->update('tx_wscommerce_domain_model_product', ['visibility' => $visibility], ['uid' => $this->productUid($sku)]);
    }

    private function listed(): array
    {
        $this->frontendRequest();
        return array_column($this->get(CatalogRepository::class)->find(new CatalogQuery([self::$demo['folder']], [], 'manual', false), 1000), 'sku');
    }

    #[Test]
    public function listingsShowCatalogProductsOnly(): void
    {
        self::assertContains('DEMO-TASSE-01', $this->listed(), 'default: catalog and search');
        $this->setVisibility('DEMO-TASSE-01', Visibility::SEARCH);
        self::assertNotContains('DEMO-TASSE-01', $this->listed(), 'search only');
        $this->setVisibility('DEMO-TASSE-01', Visibility::CATALOG);
        self::assertContains('DEMO-TASSE-01', $this->listed());
        $this->setVisibility('DEMO-TASSE-01', Visibility::NOT_INDIVIDUALLY);
        self::assertNotContains('DEMO-TASSE-01', $this->listed());
    }

    #[Test]
    public function partNotVisibleIndividuallyIsStillSoldInTheBundle(): void
    {
        // the cups are a part of the espresso bundle
        $this->setVisibility('DEMO-TASSE-01', Visibility::NOT_INDIVIDUALLY);
        $this->get(CartSession::class)->initialize($this->frontendRequest('kasse'));
        $cart = $this->get(CartService::class);
        $bundle = $this->productUid('DEMO-BUNDLE-ESPRESSO');
        $options = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_bundleoption')
            ->select(['uid'], 'tx_wscommerce_domain_model_bundleoption', ['product' => $bundle, 'deleted' => 0], [], ['sorting' => 'ASC'])->fetchFirstColumn();
        $choice = [];
        foreach ($options as $option) {
            $choice[$option] = (int)$this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_bundleselection')
                ->select(['uid'], 'tx_wscommerce_domain_model_bundleselection', ['bundle_option' => $option, 'deleted' => 0], [], ['sorting' => 'ASC'])->fetchOne();
        }
        $cart->add($bundle, 1, 0, [], [], [], $choice);
        self::assertSame(1, $cart->countItems());
    }

    #[Test]
    public function magentoValues(): void
    {
        self::assertSame(1, Visibility::fromMagento('Not Visible Individually'));
        self::assertSame(4, Visibility::fromMagento('Catalog, Search'));
        self::assertSame(2, Visibility::fromMagento('Catalog'));
        self::assertSame(1, Visibility::fromMagento('1'));
        self::assertSame(4, Visibility::fromMagento(''));
    }
}
