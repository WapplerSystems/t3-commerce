<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Checkout;

use PHPUnit\Framework\Attributes\Test;
use WapplerSystems\Commerce\Cart\CartService;
use WapplerSystems\Commerce\Cart\CartSession;
use WapplerSystems\Commerce\Cart\Exception\CartException;
use WapplerSystems\Commerce\Checkout\CheckoutCalculator;
use WapplerSystems\Commerce\Checkout\CheckoutData;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Checkout\CheckoutSummary;
use WapplerSystems\Commerce\Numbering\NumberRange;
use WapplerSystems\Commerce\Numbering\NumberRangeService;
use WapplerSystems\Commerce\Order\OrderRepository;
use WapplerSystems\Commerce\Order\OrderService;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * The checkout summary (shipping and payment methods per country, taxes, prices excl. tax, downloads) and placing an
 * order: sold out meanwhile, gapless order numbers, stock booking, order token.
 */
final class CheckoutTest extends CommerceTestCase
{
    private CartService $cart;
    private CartSession $session;
    private CheckoutCalculator $calculator;
    private CheckoutSettings $settings;
    /** @var array<string, int> title => uid */
    private array $shipping;
    /** @var array<string, int> title => uid */
    private array $payment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cart = $this->get(CartService::class);
        $this->session = $this->get(CartSession::class);
        $this->calculator = $this->get(CheckoutCalculator::class);
        $this->settings = CheckoutSettings::fromSite($this->site());
        $methods = fn(string $table) => array_map('intval', array_column(
            $this->getConnectionPool()->getConnectionForTable($table)->select(['uid', 'title'], $table, ['pid' => self::$demo['folder']])->fetchAllAssociative(),
            'uid',
            'title'
        ));
        $this->shipping = $methods('tx_wscommerce_domain_model_shippingmethod');
        $this->payment = $methods('tx_wscommerce_domain_model_paymentmethod');
        $this->session->initialize($this->frontendRequest('kasse'));
    }

    private function data(string $country, int $shipping = 0, int $payment = 0, bool $sameAddress = true): CheckoutData
    {
        return CheckoutData::fromArray([
            'email' => 'test@example.org', 'terms' => 1, 'shipping_same' => $sameAddress ? 1 : 0,
            'shipping_method' => $shipping, 'payment_method' => $payment,
            'billing' => ['first_name' => 'Max', 'last_name' => 'Test', 'street' => 'Weg 1', 'zip' => '8000', 'city' => 'Zürich', 'country' => $country],
        ]);
    }

    private function summary(CheckoutData $data, ?CheckoutSettings $settings = null, bool $render = true): CheckoutSummary
    {
        return $this->calculator->calculate($data, $settings ?? $this->settings, new PriceContext(), $this->site()->getDefaultLanguage(), $render);
    }

    private function stock(string $sku): int
    {
        return (int)$this->row('tx_wscommerce_domain_model_product', ['uid' => $this->productUid($sku)])['stock'];
    }

    private function setStock(string $sku, int $stock): void
    {
        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product')->update('tx_wscommerce_domain_model_product', ['stock' => $stock], ['uid' => $this->productUid($sku)]);
    }

    private function sequence(): int
    {
        // no row before the first number of the period
        return (int)($this->row('tx_wscommerce_sequence', ['name' => NumberRange::fromSite($this->site(), 'order')->sequenceName(time())])['value'] ?? 0);
    }

    #[Test]
    public function swissCartWithEconomyShippingAndInvoice(): void
    {
        $this->cart->add($this->productUid('DEMO-TASSE-01'), 2);
        $summary = $this->summary($this->data('CH', $this->shipping['Paket Economy'], $this->payment['Rechnung']));
        self::assertSame(['29.00', '9.00', '38.00'], [$summary->goodsTotal, $summary->shippingCost, $summary->grandTotal], 'goods below the free shipping limit');
        self::assertSame(['2.85', [['rate' => '8.1', 'amount' => '2.85']]], [$summary->taxTotal, $summary->taxLines]);
        $shares = '0';
        foreach ($summary->lineTaxes as $line) {
            $shares = bcadd($shares, (string)$line['tax'], 2);
        }
        $shares = bcadd(bcadd($shares, (string)$summary->shippingTax, 2), (string)$summary->paymentTax, 2);
        self::assertSame($summary->taxTotal, $shares, 'line shares add up to the total');
        self::assertContains('invoice', array_column($summary->paymentMethods, 'provider'));
    }

    #[Test]
    public function germanyGetsInternationalShippingAndNoInvoice(): void
    {
        $this->cart->add($this->productUid('DEMO-TASSE-01'), 2);
        $summary = $this->summary($this->data('DE', 0, $this->payment['Rechnung']));
        self::assertNotContains('invoice', array_column($summary->paymentMethods, 'provider'));
        self::assertSame((int)array_values($summary->paymentMethods)[0]['uid'], (int)$summary->paymentMethod['uid'], 'falls back to the first method offered');
        self::assertSame(['Paket international', '19'], [$summary->shippingMethod['title'], $summary->taxLines[0]['rate']]);
    }

    #[Test]
    public function pickupNeedsNoShippingAddressAndCostsNothing(): void
    {
        $this->cart->add($this->productUid('DEMO-TASSE-01'), 2);
        $summary = $this->summary($this->data('DE', $this->shipping['Abholung im Laden'], $this->payment['Vorkasse'], false));
        self::assertSame([false, '0.00'], [$summary->needsShippingAddress, $summary->shippingCost]);
    }

    #[Test]
    public function pricesExcludingTaxGetTheTaxAdded(): void
    {
        $this->cart->add($this->productUid('DEMO-TASSE-01'), 2);
        $net = new CheckoutSettings(...array_merge(get_object_vars($this->settings), ['pricesIncludeTax' => false]));
        $summary = $this->summary($this->data('CH', $this->shipping['Paket Economy'], $this->payment['Rechnung']), $net);
        self::assertSame(['38.00', '3.08', '41.08'], [$summary->netTotal, $summary->taxTotal, $summary->grandTotal]);
    }

    #[Test]
    public function downloadsOnlyNeedNoShipping(): void
    {
        $this->cart->add($this->productUid('DEMO-REZEPTBUCH'), 1);
        $summary = $this->summary($this->data('CH', 0, $this->payment['Rechnung']));
        self::assertSame([false, [], '0.00'], [$summary->needsShipping, $summary->shippingMethods, $summary->shippingCost]);
    }

    #[Test]
    public function lastPieceSoldMeanwhileWritesNothing(): void
    {
        $this->setStock('DEMO-MUEHLE-01', 1);
        $this->cart->add($this->productUid('DEMO-MUEHLE-01'), 1);
        $data = $this->data('CH', $this->shipping['Paket Economy'], $this->payment['Rechnung']);
        $summary = $this->summary($data, null, false);
        $this->setStock('DEMO-MUEHLE-01', 0); // another customer was faster
        $sequence = $this->sequence();
        try {
            $this->get(OrderService::class)->place($data, $summary, $this->settings, $this->site(), $this->site()->getDefaultLanguage(), 0);
            self::fail('order placed although sold out');
        } catch (CartException $e) {
            self::assertSame('sold_out_meanwhile', $e->reason);
        }
        self::assertSame(0, $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order')->count('uid', 'tx_wscommerce_order', []));
        self::assertSame(0, $this->stock('DEMO-MUEHLE-01'));
        self::assertSame($sequence, $this->sequence(), 'no order number used');
        self::assertNotNull($this->session->getCart(), 'cart kept');
    }

    #[Test]
    public function placedOrderGetsTheNextNumberAndBooksStock(): void
    {
        $this->setStock('DEMO-MUEHLE-01', 5);
        $this->cart->add($this->productUid('DEMO-MUEHLE-01'), 1);
        $data = $this->data('CH', $this->shipping['Abholung im Laden'], $this->payment['Barzahlung bei Abholung']);
        $sequence = $this->sequence();
        $result = $this->get(OrderService::class)->place($data, $this->summary($data, null, false), $this->settings, $this->site(), $this->site()->getDefaultLanguage(), 0);
        $order = $result['order'];
        self::assertSame($this->settings->orderNumberPrefix . str_pad((string)($sequence + 1), 6, '0', STR_PAD_LEFT), $order['order_number']);
        self::assertSame(4, $this->stock('DEMO-MUEHLE-01'));
        self::assertSame('', $order['shipping_last_name'], 'pickup: no shipping address');
        self::assertSame('pending', $order['payment_status']);
        self::assertNull($this->session->getCart(), 'cart deleted');
        $orders = $this->get(OrderRepository::class);
        self::assertSame((int)$order['uid'], (int)$orders->findByToken($result['token'])['uid']);
        self::assertNull($orders->findByToken(str_repeat('0', 64)));
    }

    #[Test]
    public function rolledBackNumberIsUsedAgain(): void
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order');
        $numbers = $this->get(NumberRangeService::class);
        $range = NumberRange::fromSite($this->site(), 'order');
        $connection->beginTransaction();
        $numbers->next($connection, $range, time());
        $connection->commit();
        self::assertSame(1, $this->sequence());
        $connection->beginTransaction();
        $numbers->next($connection, $range, time());
        $connection->rollBack();
        self::assertSame(1, $this->sequence());
    }
}
