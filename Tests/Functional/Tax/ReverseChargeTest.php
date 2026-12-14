<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Tax;

use GuzzleHttp\Promise\Create;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use WapplerSystems\Commerce\Cart\CartService;
use WapplerSystems\Commerce\Cart\CartSession;
use WapplerSystems\Commerce\Checkout\CheckoutCalculator;
use WapplerSystems\Commerce\Checkout\CheckoutData;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Invoice\InvoiceRenderer;
use WapplerSystems\Commerce\Invoice\ZugferdPdfGenerator;
use WapplerSystems\Commerce\Order\OrderService;
use WapplerSystems\Commerce\Pricing\Amount;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Tax\TaxCalculator;
use WapplerSystems\Commerce\Tax\VatIdValidator;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * EU reverse charge and VAT number validation (simulated VIES):
 * - business customers with a valid foreign EU VAT ID get net prices and no VAT.
 * - invalid or unavailable VIES responses fall back to the delivery country's VAT rate.
 * - orders and invoices store the reverse charge exemption, and the e-invoice uses category AE.
 */
final class ReverseChargeTest extends CommerceTestCase
{
    private ViesStub $vies;
    private CheckoutCalculator $calculator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->vies = new ViesStub();
        $vies = $this->vies;

        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] = [
            function (callable $next) use ($vies) {
                return function (RequestInterface $request, array $options) use ($next, $vies) {
                    if (!str_contains((string)$request->getUri(), 'vies')) {
                        return $next($request, $options);
                    }
                    $vies->calls++;
                    $body = json_decode((string)$request->getBody(), true);
                    $responseBody = match ($body['countryCode'] . $body['vatNumber']) {
                        'ATU12345678', 'FR12345678901' => ['valid' => true],
                        'ATU99999999' => ['valid' => false],
                        default => ['actionSucceed' => false, 'errorWrappers' => [['error' => 'MS_UNAVAILABLE']]],
                    };
                    return Create::promiseFor(
                        new Response(
                            (new StreamFactory())->createStream(json_encode($responseBody)),
                            200
                        )
                    );
                };
            }
        ];

        $this->get(CacheManager::class)->getCache('hash')->flushByTag('wscommerce_vies');

        // the fake VIES answer above is a global HTTP handler: the calculator's VAT ID validator uses it as it is
        $this->calculator = $this->get(CheckoutCalculator::class);
    }

    private function settings(array $overrides = []): CheckoutSettings
    {
        $settings = CheckoutSettings::fromSite($this->site());
        return new CheckoutSettings(...$overrides + get_object_vars($settings));
    }

    private function checkoutData(string $country, int $payment = 0, string $vat = ''): CheckoutData
    {
        return CheckoutData::fromArray([
            'email' => 'buyer@example.org',
            'terms' => 1,
            'shipping_same' => 1,
            'shipping_method' => 0,
            'payment_method' => $payment,
            'billing' => [
                'first_name' => 'Max',
                'last_name' => 'Test',
                'street' => 'Weg 1',
                'zip' => '8000',
                'city' => 'Zürich',
                'country' => $country,
            ],
        ] + ($vat !== '' ? ['buyer_vat_id' => $vat] : []));
    }

    private function calculate(CheckoutSettings $settings, string $country, string $vat, int $payment = 0): object
    {
        $session = $this->get(CartSession::class);
        $session->initialize($this->frontendRequest('kasse'));

        $cart = $this->get(CartService::class);
        $cart->add($this->productUid('DEMO-TASSE-01'), 2);

        return $this->calculator->calculate(
            $this->checkoutData($country, $payment, $vat),
            $settings,
            new PriceContext(),
            $this->site()->getDefaultLanguage(),
            false,
        );
    }

    #[Test]
    public function reverseChargeCalculationRespectsViesAndSettings(): void
    {
        $with = fn (array $over) => $this->settings($over);
        $calc = fn (CheckoutSettings $s, string $country, string $vat, int $payment = 0) => $this->calculate($s, $country, $vat, $payment);

        $off = $calc($with(['reverseCharge' => false, 'countries' => ['DE', 'AT']]), 'AT', 'ATU12345678');
        self::assertSame(
            [false, '20', '', 0],
            [$off->reverseCharge, $off->taxLines[0]['rate'] ?? null, $off->vatIdStatus, $this->vies->calls],
            'off: AT taxed at 20 %, no VIES call'
        );

        $rc = $with(['reverseCharge' => true, 'originCountry' => 'DE', 'countries' => ['DE', 'AT', 'FR', 'CH'], 'pricesIncludeTax' => true]);
        $s = $calc($rc, 'AT', 'ATU 123 456 78');
        $line = $s->cart->lines[0];

        // net price = gross / (1 + the shop country's rate 19 %), not the customer country's
        self::assertSame(
            [true, 'valid', '0.00', [], false, '12.18', '24.36'],
            [$s->reverseCharge, $s->vatIdStatus, $s->taxTotal, $s->taxLines, $s->pricesIncludeTax, $line->unitPrice, $line->rowTotal],
            'AT business: reverse charge, no tax, net prices (14.50 / 1.19 = 12.18)'
        );

        self::assertSame(
            bcadd(bcadd('24.36', $s->shippingCost, 2), $s->paymentFee, 2),
            $s->grandTotal,
            'grand = net goods + net shipping + net fee'
        );

        $gross = $calc($with(['reverseCharge' => false, 'countries' => ['DE', 'AT']]), 'DE', '');
        $expectedShippingNet = (new Amount($gross->shippingCost))->subtract(
            (new TaxCalculator())->share(new Amount($gross->shippingCost), '19', true)['tax']
        )->toDecimalString(2);
        self::assertSame($expectedShippingNet, $s->shippingCost, 'shipping cost net = gross / 1.19 (shipping of the same method)');

        $calc($rc, 'AT', 'ATU12345678');
        self::assertSame(1, $this->vies->calls, 'VIES asked once for the same number (cached)');

        $s = $calc($rc, 'AT', 'ATU99999999');
        self::assertSame(
            [false, 'invalid', '20'],
            [$s->reverseCharge, $s->vatIdStatus, $s->taxLines[0]['rate'] ?? null],
            'invalid number: status invalid, VAT charged (AT 20 %)'
        );

        $s = $calc($rc, 'AT', 'ATU11111111');
        $calc($rc, 'AT', 'ATU11111111');
        self::assertSame(
            [false, 'unavailable', 3, false],
            [
                $s->reverseCharge,
                $s->vatIdStatus,
                $this->vies->calls,
                $this->get(CacheManager::class)->getCache('hash')->has('wscommerce_vies_' . hash('sha256', 'ATU11111111')),
            ],
            'VIES unavailable: VAT charged; asked once per request, not stored in the cache'
        );

        $before = $this->vies->calls;
        $s = $calc($rc, 'AT', 'ATU123');
        self::assertSame(
            ['invalid', $before],
            [$s->vatIdStatus, $this->vies->calls],
            'wrong format: invalid without asking VIES'
        );

        $s = $calc($rc, 'DE', 'DE123456789');
        self::assertSame(
            [false, '', '19'],
            [$s->reverseCharge, $s->vatIdStatus, $s->taxLines[0]['rate'] ?? null],
            'same country as the shop: no reverse charge, not checked'
        );

        $s = $calc($rc, 'CH', 'ATU12345678');
        self::assertSame(
            [false, ''],
            [$s->reverseCharge, $s->vatIdStatus],
            'delivery outside the EU: no reverse charge (export rules via tax rates)'
        );

        $s = $calc($rc, 'AT', 'FR12345678901');
        self::assertSame(true, $s->reverseCharge, 'VAT number of a third member state, delivery to AT: reverse charge');

        $s = $calc($with(['reverseCharge' => true, 'originCountry' => 'CH', 'countries' => ['CH', 'AT']]), 'AT', 'ATU12345678');
        self::assertSame(false, $s->reverseCharge, 'shop outside the EU (CH): never reverse charge');

        $net = $calc($with(['reverseCharge' => true, 'originCountry' => 'DE', 'countries' => ['DE', 'AT'], 'pricesIncludeTax' => false]), 'AT', 'ATU12345678');
        self::assertSame(
            [true, '14.50', '0.00'],
            [$net->reverseCharge, $net->cart->lines[0]->unitPrice, $net->taxTotal],
            'net prices shop: prices stay, tax 0'
        );
    }

    #[Test]
    public function placedOrderStoresReverseChargeAndInvoicesUseExemption(): void
    {
        $rc = $this->settings(['reverseCharge' => true, 'originCountry' => 'DE', 'countries' => ['DE', 'AT', 'FR', 'CH'], 'pricesIncludeTax' => true]);
        $payment = $this->methodUid('tx_wscommerce_domain_model_paymentmethod', 'Rechnung');

        $session = $this->get(CartSession::class);
        $session->initialize($this->frontendRequest('kasse'));
        $this->get(CartService::class)->add($this->productUid('DEMO-TASSE-01'), 2);

        $checkout = $this->checkoutData('AT', $payment, 'ATU12345678');
        $summary = $this->calculator->calculate($checkout, $rc, new PriceContext(), $this->site()->getDefaultLanguage(), false);
        $order = $this->get(OrderService::class)->place($checkout, $summary, $rc, $this->site(), $this->site()->getDefaultLanguage(), 0)['order'];

        $items = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order_item')
            ->select(['unit_price', 'row_total', 'tax_amount', 'tax_rate'], 'tx_wscommerce_order_item', ['order_uid' => $order['uid']])
            ->fetchAllAssociative();

        self::assertSame(
            [1, 0, '0.00', '12.1800', '0.0000'],
            [(int)$order['reverse_charge'], (int)$order['prices_include_tax'], $order['tax_total'], $items[0]['unit_price'], $items[0]['tax_amount']],
            'order: reverse_charge, net, no tax'
        );

        $xml = $this->get(ZugferdPdfGenerator::class)->xrechnung($order, $this->site());
        self::assertSame(
            [true, true, true, false],
            [
                str_contains($xml, '<ram:CategoryCode>AE</ram:CategoryCode>'),
                str_contains($xml, 'VATEX-EU-AE'),
                str_contains($xml, 'ATU12345678'),
                str_contains($xml, '<ram:CategoryCode>S</ram:CategoryCode>'),
            ],
            'e-invoice: category AE with exemption reason'
        );

        $html = $this->get(InvoiceRenderer::class)->render($order, $this->site(), null, false);
        self::assertTrue(str_contains($html, 'Steuerschuldnerschaft des Leistungsempfängers'), 'invoice: reverse charge note');
    }
}

final class ViesStub
{
    public int $calls = 0;
}