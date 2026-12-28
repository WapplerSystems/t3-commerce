<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Analytics;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Page\AssetCollector;
use TYPO3\CMS\Core\Page\Event\BeforeJavaScriptsRenderingEvent;
use WapplerSystems\Commerce\Analytics\EventListener\AddMatomoScript;
use WapplerSystems\Commerce\Analytics\MatomoTracking;
use WapplerSystems\Commerce\Cart\CartService;
use WapplerSystems\Commerce\Cart\CartSession;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Matomo e-commerce data (commerce.analytics.matomo): products in the default language with the categories of the
 * configurable parent, the cart for trackEcommerceCartUpdate, the order on the script tag, the script on every page.
 */
final class MatomoTrackingTest extends CommerceTestCase
{
    protected function siteSettings(): array
    {
        return ['analytics' => ['matomo' => true]];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser();
        $this->get(AssetCollector::class)->removeJavaScript(MatomoTracking::SCRIPT_ID);
    }

    #[Test]
    public function variantHasTheCategoriesOfItsParent(): void
    {
        $product = $this->get(MatomoTracking::class)->product($this->productUid('DEMO-BOHNEN-250'));

        self::assertSame('DEMO-BOHNEN-250', $product['sku'] ?? null);
        self::assertSame(['Kaffee'], $product['categories'] ?? null, 'categories of the configurable parent');
    }

    #[Test]
    public function cartListsSkuNameCategoriesPriceAndQuantity(): void
    {
        $this->get(CartSession::class)->initialize($this->frontendRequest('kasse'));
        $cart = $this->get(CartService::class);
        $cart->add($this->productUid('DEMO-SHIRT-01'), 2);

        $data = $this->get(MatomoTracking::class)->cart($cart->build(new PriceContext(), $this->site()->getDefaultLanguage()));

        self::assertCount(1, $data['items']);
        $item = $data['items'][0];
        self::assertSame(['DEMO-SHIRT-01', ['Bekleidung'], 2], [$item['sku'], $item['categories'], $item['quantity']]);
        self::assertEqualsWithDelta($item['price'] * 2, $data['total'], 0.001, 'total = subtotal of the cart');
    }

    #[Test]
    public function orderTravelsOnTheScriptTag(): void
    {
        $order = $this->placeOrder(['DEMO-SHIRT-01' => 1]);
        $items = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order_item')
            ->select(['*'], 'tx_wscommerce_order_item', ['order_uid' => (int)$order['uid']])->fetchAllAssociative();

        $this->get(MatomoTracking::class)->order($this->site(), $order, $items);

        $script = $this->get(AssetCollector::class)->getJavaScripts(true)[MatomoTracking::SCRIPT_ID] ?? null;
        self::assertNotNull($script, 'priority script registered');
        $data = json_decode($script['attributes']['data-wsc-matomo-order'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame((string)$order['order_number'], $data['id']);
        self::assertEqualsWithDelta((float)$order['grand_total'], $data['grandTotal'], 0.001);
        self::assertSame('DEMO-SHIRT-01', $data['items'][0]['sku']);
    }

    #[Test]
    public function listenerAddsTheScriptOnlyWhenSwitchedOn(): void
    {
        $this->frontendRequest();
        $collector = $this->get(AssetCollector::class);
        $listener = $this->get(AddMatomoScript::class);

        $listener(new BeforeJavaScriptsRenderingEvent($collector, false, true));
        self::assertTrue($collector->hasJavaScript(MatomoTracking::SCRIPT_ID), 'on: script on the page');

        $collector->removeJavaScript(MatomoTracking::SCRIPT_ID);
        $this->changeSiteSettings(['analytics' => ['matomo' => false]]);
        $this->frontendRequest();
        $listener(new BeforeJavaScriptsRenderingEvent($collector, false, true));
        self::assertFalse($collector->hasJavaScript(MatomoTracking::SCRIPT_ID), 'off: no script');
    }
}
