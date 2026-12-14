<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Cart;

use PHPUnit\Framework\Attributes\Test;
use WapplerSystems\Commerce\Cart\Exception\CartException;
use WapplerSystems\Commerce\Cart\CartService;
use WapplerSystems\Commerce\Cart\CartSession;
use WapplerSystems\Commerce\Checkout\CheckoutCalculator;
use WapplerSystems\Commerce\Checkout\CheckoutData;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Order\OrderService;
use WapplerSystems\Commerce\Order\OrderWorkflow;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Bundle products: required selections, dynamic/fixed price building, tax on parts,
 * stock limits with quantity notices and order/cancellation stock bookings.
 */
final class BundleTest extends CommerceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser();
    }

    #[Test]
    public function bundleIsRefusedWithoutRequiredChoice(): void
    {
        $espresso = $this->productUid('DEMO-BUNDLE-ESPRESSO');
        $cart = $this->get(CartService::class);

        $this->newGuestCart();
        $reason = null;
        try {
            $cart->add($espresso, 1);
        } catch (CartException $e) {
            $reason = [$e->reason, $e->arguments];
        }

        self::assertSame(
            ['bundle_option_required', ['Bohnen']],
            $reason,
            'bundle without choice refused, names the first required option'
        );
    }

    #[Test]
    public function dynamicBundleBuildsPartsWithIndividualPricesAndTax(): void
    {
        $cart = $this->get(CartService::class);
        $ctx = new PriceContext();
        $language = $this->site()->getDefaultLanguage();
        $espresso = $this->productUid('DEMO-BUNDLE-ESPRESSO');
        [$oBohnen, $oTassen, $oMuehle] = array_column($this->bundleOptions($espresso), 'uid');

        // The script temporarily set DEMO-BOHNEN-500 to the reduced tax rate to check per-part tax.
        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product')
            ->update('tx_wscommerce_domain_model_product', ['tax_class' => 'reduced'], ['uid' => $this->productUid('DEMO-BOHNEN-500')]);

        $bohnenSel = $this->selectionUid($oBohnen, 'DEMO-BOHNEN-500');
        $tassenSel = $this->selectionUid($oTassen, 'DEMO-TASSE-01');

        $this->newGuestCart();
        $cart->add($espresso, 2, 0, [], [], [], [
            $oBohnen => $bohnenSel,
            $oTassen => $tassenSel,
        ], [$tassenSel => 2]);

        $lines = $this->cartLines();
        self::assertSame(
            [
                ['part', 'DEMO-BOHNEN-500', 2, '27.90', '55.80', 'reduced'],
                ['part', 'DEMO-TASSE-01', 4, '14.50', '58.00', 'standard'],
            ],
            $lines,
            'dynamic: two part lines, own prices, quantity per bundle × 2 (tasse qty changed to 2)'
        );

        $build = $cart->build($ctx, $language);
        self::assertSame(
            ['113.80', true, '113.80', 2, 2],
            [
                $build->subtotal,
                $build->lines[0]->bundleFirst,
                $build->lines[0]->bundleTotal,
                $build->lines[0]->bundleQty,
                $build->itemCount,
            ],
            'dynamic: subtotal = parts, head data on first part (total 113.80, 2 bundles)'
        );

        $sum = $this->get(CheckoutCalculator::class)->calculate(
            $this->checkoutData(
                'CH',
                $this->methodUid('tx_wscommerce_domain_model_shippingmethod', 'Paket Economy'),
                $this->methodUid('tx_wscommerce_domain_model_paymentmethod', 'Rechnung')
            ),
            CheckoutSettings::fromSite($this->site()),
            $ctx,
            $language,
            false
        );

        $partTax = array_map(
            fn($line) => [
                $line->sku,
                $sum->lineTaxes[$line->uid]['rate'] ?? null,
                $sum->lineTaxes[$line->uid]['tax'] ?? null,
            ],
            $sum->cart->lines
        );
        self::assertSame(
            [
                ['DEMO-BOHNEN-500', '2.6', '1.41'],
                ['DEMO-TASSE-01', '8.1', '4.35'],
            ],
            $partTax,
            'checkout: tax per part with its own rate (beans 2.6 % of 55.80, cups 8.1 % of 58.00 = 4.35)'
        );

        self::assertSame(
            '1.7200',
            $sum->weight,
            'weight from the parts (2 × 0.5 + 4 × 0.18)'
        );
    }

    #[Test]
    public function fixedBundleBuildsHeadWithAdjustmentAndZeroParts(): void
    {
        $cart = $this->get(CartService::class);
        $kurs = $this->productUid('DEMO-BUNDLE-KURS');
        [$oKurs, $oBuch] = array_column($this->bundleOptions($kurs), 'uid');

        $kursSel = $this->selectionUid($oKurs, 'DEMO-KURS-LATTE');
        $buchSel = $this->selectionUid($oBuch, 'DEMO-REZEPTBUCH');

        $this->newGuestCart();
        $cart->add($kurs, 1, 0, [], [], [], [
            $oKurs => $kursSel,
            $oBuch => [$buchSel],
        ]);

        $lines = $this->cartLines();
        self::assertSame(
            [
                ['head', 'DEMO-BUNDLE-KURS', 1, '499.00', '499.00', 'standard'],
                ['part', 'DEMO-KURS-LATTE', 1, '0.00', '0.00', 'standard'],
                ['part', 'DEMO-REZEPTBUCH', 1, '0.00', '0.00', 'standard'],
            ],
            $lines,
            'fixed: head 899 − 400 (Latte selection) = 499 in bundle tax class, parts at 0'
        );
    }

    #[Test]
    public function stockLimitReducesBundleQuantityAndAddsNotice(): void
    {
        $cart = $this->get(CartService::class);
        $ctx = new PriceContext();
        $language = $this->site()->getDefaultLanguage();
        $espresso = $this->productUid('DEMO-BUNDLE-ESPRESSO');
        [$oBohnen, $oTassen, $oMuehle] = array_column($this->bundleOptions($espresso), 'uid');
        $b250 = $this->productUid('DEMO-BOHNEN-250');

        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product')
            ->update('tx_wscommerce_domain_model_product', ['stock' => 3], ['uid' => $b250]);
        $this->resetBundleResolver();

        $this->newGuestCart();
        $reason = null;
        try {
            $cart->add($espresso, 4, 0, [], [], [], [
                $oBohnen => $this->selectionUid($oBohnen, 'DEMO-BOHNEN-250'),
                $oTassen => $this->selectionUid($oTassen, 'DEMO-TASSE-01'),
            ]);
        } catch (CartException $e) {
            $reason = $e->reason;
        }

        self::assertSame(
            'stock_insufficient',
            $reason,
            'add 4 bundles with 3 beans in stock: refused'
        );

        $cart->add($espresso, 3, 0, [], [], [], [
            $oBohnen => $this->selectionUid($oBohnen, 'DEMO-BOHNEN-250'),
            $oTassen => $this->selectionUid($oTassen, 'DEMO-TASSE-01'),
        ]);
        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product')
            ->update('tx_wscommerce_domain_model_product', ['stock' => 2], ['uid' => $b250]);
        $this->resetBundleResolver();

        $build = $cart->build($ctx, $language);
        self::assertSame(
            [2, true],
            [
                $build->lines[0]->bundleQty,
                in_array('quantity_reduced', array_column($build->notices, 'key'), true),
            ],
            'stock drops to 2: bundle reduced to 2 with notice'
        );
    }

    #[Test]
    public function placingBundleOrderBooksAndCancellationRestoresStock(): void
    {
        $cart = $this->get(CartService::class);
        $ctx = new PriceContext();
        $language = $this->site()->getDefaultLanguage();
        $espresso = $this->productUid('DEMO-BUNDLE-ESPRESSO');
        [$oBohnen, $oTassen, $oMuehle] = array_column($this->bundleOptions($espresso), 'uid');
        $b250 = $this->productUid('DEMO-BOHNEN-250');
        $tasse = $this->productUid('DEMO-TASSE-01');

        $this->newGuestCart();
        $cart->add($espresso, 1, 0, [], [], [], [
            $oBohnen => $this->selectionUid($oBohnen, 'DEMO-BOHNEN-250'),
            $oTassen => $this->selectionUid($oTassen, 'DEMO-TASSE-01'),
        ]);

        $tStock = (int)$this->row('tx_wscommerce_domain_model_product', ['uid' => $tasse])['stock'];
        $bStock = (int)$this->row('tx_wscommerce_domain_model_product', ['uid' => $b250])['stock'];

        $checkoutData = $this->checkoutData(
            'CH',
            $this->methodUid('tx_wscommerce_domain_model_shippingmethod', 'Paket Economy'),
            $this->methodUid('tx_wscommerce_domain_model_paymentmethod', 'Rechnung')
        );
        $settings = CheckoutSettings::fromSite($this->site());
        $sum = $this->get(CheckoutCalculator::class)->calculate($checkoutData, $settings, $ctx, $language, false);
        $order = $this->get(OrderService::class)->place($checkoutData, $sum, $settings, $this->site(), $language, 0)['order'];

        $items = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order_item')
            ->select(['sku', 'quantity', 'row_total', 'details'], 'tx_wscommerce_order_item', ['order_uid' => $order['uid']], [], ['sorting' => 'ASC'])
            ->fetchAllAssociative();
        self::assertSame(
            [
                ['DEMO-BOHNEN-250', 1, 'Teil von: Espresso-Paket (1 ×)'],
                ['DEMO-TASSE-01', 3, 'Teil von: Espresso-Paket (1 ×)'],
            ],
            array_map(fn($item) => [$item['sku'], (int)$item['quantity'], $item['details']], $items),
            'order: two part items with "Teil von" detail'
        );

        self::assertSame(
            [$bStock - 1, $tStock - 3],
            [$this->stock('DEMO-BOHNEN-250'), $this->stock('DEMO-TASSE-01')],
            'stock of the parts booked (beans −1, cups −3)'
        );

        $this->get(OrderWorkflow::class)->change((int)$order['uid'], 'status', 'canceled', $GLOBALS['BE_USER'], '', false, '', 'new');

        self::assertSame(
            [$bStock, $tStock],
            [$this->stock('DEMO-BOHNEN-250'), $this->stock('DEMO-TASSE-01')],
            'cancel gives the parts back'
        );
    }

    private function newGuestCart(): void
    {
        $this->get(CartSession::class)->initialize($this->frontendRequest('kasse'));
    }

    private function cartLines(): array
    {
        $cart = $this->get(CartService::class);
        return array_map(
            fn($line) => [$line->bundleRole, $line->sku, $line->quantity, $line->unitPrice, $line->rowTotal, $line->taxClass],
            $cart->build(new PriceContext(), $this->site()->getDefaultLanguage())->lines
        );
    }

    private function checkoutData(string $country, int $shipping, int $payment): CheckoutData
    {
        return CheckoutData::fromArray([
            'email' => 'test@example.org',
            'terms' => 1,
            'shipping_same' => 1,
            'shipping_method' => $shipping,
            'payment_method' => $payment,
            'billing' => [
                'first_name' => 'Max',
                'last_name' => 'Test',
                'street' => 'Weg 1',
                'zip' => '8000',
                'city' => 'Zürich',
                'country' => $country,
            ],
        ]);
    }

    /** @return list<array{uid: int, title: string}> */
    private function bundleOptions(int $productUid): array
    {
        return $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_bundleoption')
            ->select(['uid', 'title'], 'tx_wscommerce_domain_model_bundleoption', ['product' => $productUid, 'deleted' => 0], [], ['sorting' => 'ASC'])
            ->fetchAllAssociative();
    }

    private function selectionUid(int $optionUid, string $sku): int
    {
        return (int)$this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_bundleselection')
            ->executeQuery(
                'SELECT s.uid FROM tx_wscommerce_domain_model_bundleselection s JOIN tx_wscommerce_domain_model_product p ON p.uid = s.selection_product WHERE s.bundle_option = ? AND p.sku = ? AND s.deleted = 0',
                [$optionUid, $sku]
            )
            ->fetchOne();
    }

    private function stock(string $sku): int
    {
        return (int)$this->row('tx_wscommerce_domain_model_product', ['uid' => $this->productUid($sku)])['stock'];
    }

    private function resetBundleResolver(): void
    {
        $cart = $this->get(CartService::class);
        $bundles = \Closure::bind(fn() => $this->bundles, $cart, CartService::class)();
        $bundles->reset();
    }
}