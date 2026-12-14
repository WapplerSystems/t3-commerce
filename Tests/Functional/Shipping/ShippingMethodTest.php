<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Shipping;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use WapplerSystems\Commerce\Cart\CartService;
use WapplerSystems\Commerce\Cart\CartSession;
use WapplerSystems\Commerce\Checkout\CheckoutCalculator;
use WapplerSystems\Commerce\Checkout\CheckoutData;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Pricing\Amount;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Shipping\ShippingMethodRepository;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Weight rate parsing and boundary conditions, checkout method availability by parcel weight,
 * weight of downloadable products, and DataHandler validation of weight_rates.
 */
final class ShippingMethodTest extends CommerceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser();
    }

    private function checkoutData(string $country, int $shippingMethod = 0, int $paymentMethod = 0, bool $shippingSame = true, array $extra = []): CheckoutData
    {
        return CheckoutData::fromArray($extra + [
            'email' => 'test@example.org',
            'terms' => 1,
            'shipping_same' => $shippingSame ? 1 : 0,
            'shipping_method' => $shippingMethod,
            'payment_method' => $paymentMethod,
            'billing' => ['first_name' => 'Max', 'last_name' => 'Test', 'street' => 'Weg 1', 'zip' => '8000', 'city' => 'Zürich', 'country' => $country],
        ]);
    }

    #[Test]
    public function parseRatesFormatsSortsAndIsStrict(): void
    {
        self::assertSame(
            [['2', '9'], ['10', '14.50'], ['30', '24']],
            ShippingMethodRepository::parseRates("10 kg: 14,50\n2 = 9\n\n30;24"),
            'parse: comma, kg, sorting'
        );
        self::assertSame(
            null,
            ShippingMethodRepository::parseRates("2 = 9\nbis 5 kg 12"),
            'parse: invalid line → null'
        );
        self::assertSame(
            [],
            ShippingMethodRepository::parseRates(''),
            'parse: empty → []'
        );
    }

    #[Test]
    public function weightPriceUsesWeightBreaks(): void
    {
        $method = ['price' => '5', 'weight_rates' => "2 = 9\n10 = 14.50"];
        self::assertSame('9', ShippingMethodRepository::weightPrice($method, '0'), 'weight 0 → first step');
        self::assertSame('9', ShippingMethodRepository::weightPrice($method, '2'), 'weight exactly 2 → first step');
        self::assertSame('14.50', ShippingMethodRepository::weightPrice($method, '2.0001'), '2.0001 → second');
        self::assertSame(false, ShippingMethodRepository::weightPrice($method, '10.5'), 'above last → false');
        self::assertSame(null, ShippingMethodRepository::weightPrice(['price' => '5'], '99'), 'no rates → null (flat)');
    }

    #[Test]
    public function costFreeFromOverridesWeightRate(): void
    {
        $method = ['price' => '5', 'weight_rates' => "2 = 9\n10 = 14.50"];
        self::assertSame(
            '0.0000',
            (string)ShippingMethodRepository::cost($method + ['free_from' => '100'], new Amount('100'), '5'),
            'free from still wins'
        );
    }

    #[Test]
    public function internationalWeightRatesInCheckout(): void
    {
        $grinder = $this->productUid('DEMO-MUEHLE-01');
        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product')
            ->update('tx_wscommerce_domain_model_product', ['stock' => 500], ['uid' => $grinder]);

        $settings = CheckoutSettings::fromSite($this->site());
        $language = $this->site()->getDefaultLanguage();
        $priceContext = new PriceContext();
        $payVorkasse = $this->methodUid('tx_wscommerce_domain_model_paymentmethod', 'Vorkasse');
        $session = $this->get(CartSession::class);
        $cart = $this->get(CartService::class);
        $calculator = $this->get(CheckoutCalculator::class);

        $sum = null;
        foreach ([[1, '0.3400', '19.00'], [10, '3.4000', '29.00'], [100, '34.0000', 'n/a']] as [$qty, $expectedWeight, $expectedCost]) {
            $session->initialize($this->frontendRequest('kasse'));
            $cart->add($grinder, $qty);
            $sum = $calculator->calculate($this->checkoutData('DE', 0, $payVorkasse), $settings, $priceContext, $language);

            $internationalCost = 'n/a';
            foreach ($sum->shippingMethods as $method) {
                if ($method['title'] === 'Paket international') {
                    $internationalCost = $method['cost'];
                    break;
                }
            }

            self::assertSame(
                [$expectedWeight, $expectedCost],
                [$sum->weight, $internationalCost],
                "DE, $qty grinders ($expectedWeight kg): international $expectedCost"
            );
        }

        self::assertSame(
            ['Abholung im Laden', 1],
            [$sum->shippingMethod['title'] ?? null, count($sum->shippingMethods)],
            '34 kg: falls back to pickup (only method left)'
        );
    }

    #[Test]
    public function downloadableProductsWeighNothing(): void
    {
        $settings = CheckoutSettings::fromSite($this->site());
        $language = $this->site()->getDefaultLanguage();
        $priceContext = new PriceContext();
        $payVorkasse = $this->methodUid('tx_wscommerce_domain_model_paymentmethod', 'Vorkasse');

        $session = $this->get(CartSession::class);
        $cart = $this->get(CartService::class);
        $session->initialize($this->frontendRequest('kasse'));
        $cart->add($this->productUid('DEMO-MUEHLE-01'), 1);
        $cart->add($this->productUid('DEMO-VIDEO-MILCH'), 1);

        $sum = $this->get(CheckoutCalculator::class)->calculate(
            $this->checkoutData('DE', 0, $payVorkasse),
            $settings,
            $priceContext,
            $language
        );

        self::assertSame('0.3400', $sum->weight, 'downloads weigh nothing');
    }

    #[Test]
    public function dataHandlerRejectsUnreadableWeightRatesAndAcceptsValidRates(): void
    {
        $uid = $this->methodUid('tx_wscommerce_domain_model_shippingmethod', 'Paket international');
        $before = $this->row('tx_wscommerce_domain_model_shippingmethod', ['uid' => $uid])['weight_rates'];

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start(['tx_wscommerce_domain_model_shippingmethod' => [$uid => ['weight_rates' => "bis 5 kg 12 Franken", 'title' => 'Paket international']]], []);
        $dataHandler->process_datamap();

        $after = $this->row('tx_wscommerce_domain_model_shippingmethod', ['uid' => $uid])['weight_rates'];
        self::assertSame(
            [true, true],
            [$after === $before, count($dataHandler->errorLog) > 0 || str_contains(json_encode($dataHandler->errorLog), 'Weight')],
            'invalid rates not saved, error logged'
        );

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start(['tx_wscommerce_domain_model_shippingmethod' => [$uid => ['weight_rates' => "3 = 20\n30 = 50"]]], []);
        $dataHandler->process_datamap();

        self::assertSame(
            "3 = 20\n30 = 50",
            $this->row('tx_wscommerce_domain_model_shippingmethod', ['uid' => $uid])['weight_rates'],
            'valid rates saved'
        );
    }
}