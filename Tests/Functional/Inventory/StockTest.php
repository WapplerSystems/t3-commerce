<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Inventory;

use PHPUnit\Framework\Attributes\Test;
use WapplerSystems\Commerce\Cart\CartService;
use WapplerSystems\Commerce\Cart\CartSession;
use WapplerSystems\Commerce\Cart\Exception\CartException;
use WapplerSystems\Commerce\Catalog\CatalogQuery;
use WapplerSystems\Commerce\Catalog\CatalogRepository;
use WapplerSystems\Commerce\Checkout\CheckoutCalculator;
use WapplerSystems\Commerce\Checkout\CheckoutData;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Order\OrderService;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Stock handling in catalog and cart: backorder limits, low-stock notifications and hiding sold-out
 * products, including configurable variants.
 */
final class StockTest extends CommerceTestCase
{
    private function setProductFields(string $sku, array $fields): void
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product');
        $connection->update('tx_wscommerce_domain_model_product', $fields, ['uid' => $this->productUid($sku)]);
    }

    private function productField(string $sku, string $field): mixed
    {
        return $this->row('tx_wscommerce_domain_model_product', ['uid' => $this->productUid($sku)])[$field] ?? null;
    }

    private function stock(string $sku): int
    {
        return (int)$this->productField($sku, 'stock');
    }

    private function guestSession(): void
    {
        $this->get(CartSession::class)->initialize($this->frontendRequest('kasse'));
    }

    private function cartExceptionReason(callable $fn): ?string
    {
        try {
            $fn();
            return null;
        } catch (CartException $e) {
            return $e->reason;
        }
    }

    /**
     * @return int number of emails whose subject contains the low-stock marker "Mindestbestand"
     */
    private function lowStockMailCount(): int
    {
        return count(array_filter(
            $this->mailSubjects(),
            static fn(string $subject): bool => str_contains($subject, 'Mindestbestand')
        ));
    }

    #[Test]
    public function addingMoreThanStockWithoutBackordersIsRefused(): void
    {
        $this->setProductFields('DEMO-MUEHLE-01', ['stock' => 1, 'backorders' => 0]);
        $this->guestSession();
        $reason = $this->cartExceptionReason(
            fn() => $this->get(CartService::class)->add($this->productUid('DEMO-MUEHLE-01'), 3)
        );
        self::assertSame('stock_insufficient', $reason, 'no backorders: 3 of 1 refused');
    }

    #[Test]
    public function backordersAllowNegativeStockAndSendLowStockMailOnlyOnce(): void
    {
        $session = $this->get(CartSession::class);
        $cart = $this->get(CartService::class);
        $calculator = $this->get(CheckoutCalculator::class);
        $orders = $this->get(OrderService::class);
        $settings = CheckoutSettings::fromSite($this->site());
        $language = $this->site()->getDefaultLanguage();
        $ctx = new PriceContext();

        $this->setProductFields('DEMO-MUEHLE-01', ['backorders' => 1, 'stock' => 7]);

        // First order crosses the low-stock threshold from above
        $this->guestSession();
        $cart->add($this->productUid('DEMO-MUEHLE-01'), 3);
        $cart->add($this->productUid('DEMO-MUEHLE-01'), 6);

        $shipUid = $this->methodUid('tx_wscommerce_domain_model_shippingmethod', 'Paket Economy');
        $payUid = $this->methodUid('tx_wscommerce_domain_model_paymentmethod', 'Rechnung');
        $d = CheckoutData::fromArray([
            'email' => 'test@example.org',
            'terms' => 1,
            'shipping_same' => 1,
            'shipping_method' => $shipUid,
            'payment_method' => $payUid,
            'billing' => [
                'first_name' => 'Max',
                'last_name' => 'Test',
                'street' => 'Weg 1',
                'zip' => '8000',
                'city' => 'Zürich',
                'country' => 'CH',
            ],
        ]);

        $sum = $calculator->calculate($d, $settings, $ctx, $language, false);
        self::assertSame(9, $sum->cart->lines[0]->quantity, 'backorders: cart takes 9 of 7');

        $low = new CheckoutSettings(...array_merge(get_object_vars($settings), ['lowStockThreshold' => 5]));
        $before = $this->lowStockMailCount();
        $orders->place($d, $sum, $low, $this->site(), $language, 0);

        self::assertSame(-2, $this->stock('DEMO-MUEHLE-01'), 'stock 7 − 9 = −2');
        self::assertSame($before + 1, $this->lowStockMailCount(), 'low-stock mail sent (crossed 5)');

        // Second order below the threshold: no new mail
        $this->guestSession();
        $cart->add($this->productUid('DEMO-MUEHLE-01'), 1);
        $sum = $calculator->calculate($d, $settings, $ctx, $language, false);
        $orders->place($d, $sum, $low, $this->site(), $language, 0);
        self::assertSame($before + 1, $this->lowStockMailCount(), 'already below: no second mail');

        // Threshold 0 (default) = off
        $this->setProductFields('DEMO-TASSE-01', ['stock' => 3]);
        $this->guestSession();
        $cart->add($this->productUid('DEMO-TASSE-01'), 2);
        $sum = $calculator->calculate($d, $settings, $ctx, $language, false);
        $orders->place($d, $sum, $settings, $this->site(), $language, 0);
        self::assertSame($before + 1, $this->lowStockMailCount(), 'threshold off: no mail');
    }

    #[Test]
    public function soldOutProductsAreHiddenRespectingBackordersAndConfigurableVariants(): void
    {
        $catalog = $this->get(CatalogRepository::class);
        $folder = [self::$demo['folder']];
        $count = fn(bool $hide): int => $catalog->count(new CatalogQuery($folder, [], 'manual', $hide));

        $this->setProductFields('DEMO-TASSE-01', ['stock' => 0, 'backorders' => 0]);
        $this->setProductFields('DEMO-MUEHLE-01', ['stock' => 0, 'backorders' => 1]);

        $all = $count(false);
        self::assertSame(
            $all - 1,
            $count(true),
            'hide sold out: cup (0, no backorders) gone, grinder (backorders) stays'
        );

        $jackeUid = $this->productUid('DEMO-JACKE');
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product');
        $variantStock = $connection->select(
            ['uid', 'stock'],
            'tx_wscommerce_domain_model_product',
            ['parent' => $jackeUid, 'deleted' => 0]
        )->fetchAllAssociative();

        $connection->update('tx_wscommerce_domain_model_product', ['stock' => 0], ['parent' => $jackeUid]);
        self::assertSame($all - 2, $count(true), 'configurable without available variant hidden too');

        $connection->update(
            'tx_wscommerce_domain_model_product',
            ['backorders' => 1],
            ['uid' => (int)$variantStock[0]['uid']]
        );
        self::assertSame($all - 1, $count(true), 'one variant on backorder: configurable visible again');

        foreach ($variantStock as $v) {
            $connection->update(
                'tx_wscommerce_domain_model_product',
                ['stock' => (int)$v['stock'], 'backorders' => 0],
                ['uid' => (int)$v['uid']]
            );
        }
        self::assertSame($all, $count(false), 'nothing hidden without the option');
    }
}