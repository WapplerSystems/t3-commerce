<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Tax;

use PHPUnit\Framework\Attributes\Test;
use WapplerSystems\Commerce\Cart\CartService;
use WapplerSystems\Commerce\Cart\CartSession;
use WapplerSystems\Commerce\Checkout\CheckoutCalculator;
use WapplerSystems\Commerce\Checkout\CheckoutData;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * US sales tax: a rate per state wins over the country rate; the state is stored with the order as code, whether
 * the customer entered "Michigan" or "MI".
 */
final class RegionTaxTest extends CommerceTestCase
{
    protected function siteSettings(): array
    {
        return ['countries' => 'CH,US'];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_taxrate');
        foreach ([['US', '', '0'], ['US', 'Michigan', '8.25'], ['US', 'CA', '7.25']] as [$country, $region, $rate]) {
            $connection->insert('tx_wscommerce_domain_model_taxrate', ['pid' => self::$demo['folder'], 'title' => "US $region", 'tax_class' => 'standard', 'country' => $country, 'region' => $region, 'rate' => $rate]);
        }
        // a shipping method for the USA
        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_shippingmethod')->insert('tx_wscommerce_domain_model_shippingmethod', [
            'pid' => self::$demo['folder'], 'title' => 'Table rate', 'price' => '15', 'value_rates' => "0 = 15\n50 = 10\n100 = 5", 'countries' => 'US', 'tax_class' => 'standard',
        ]);
    }

    private function summary(string $region)
    {
        $this->get(CartSession::class)->initialize($this->frontendRequest('kasse'));
        $this->get(CartService::class)->add($this->productUid('DEMO-TASSE-01'), 4);
        $data = CheckoutData::fromArray([
            'email' => 'roni@example.com', 'terms' => 1, 'shipping_same' => 1,
            'shipping_method' => $this->methodUid('tx_wscommerce_domain_model_shippingmethod', 'Table rate'),
            'payment_method' => $this->methodUid('tx_wscommerce_domain_model_paymentmethod', 'Vorkasse'),
            'billing' => ['first_name' => 'Veronica', 'last_name' => 'Costello', 'street' => '6146 Honey Bluff Parkway', 'zip' => '49628-7978', 'city' => 'Calder', 'region' => $region, 'country' => 'US'],
        ]);
        return [$data, $this->get(CheckoutCalculator::class)->calculate($data, CheckoutSettings::fromSite($this->site()), new PriceContext(), $this->site()->getDefaultLanguage(), false)];
    }

    #[Test]
    public function stateRateWinsOverTheCountryRate(): void
    {
        [, $michigan] = $this->summary('Michigan');
        self::assertSame('8.25', $michigan->taxLines[0]['rate'] ?? null, 'Michigan by name');
        self::assertSame('10.00', $michigan->shippingCost, 'goods 58.00: table rate from 50 → 10');
        [, $california] = $this->summary('ca');
        self::assertSame('7.25', $california->taxLines[0]['rate'] ?? null, 'California by code, lower case');
        [, $texas] = $this->summary('TX');
        self::assertSame('0.00', $texas->taxTotal, 'other state: the country rate (0)');
    }

    #[Test]
    public function orderStoresTheStateAsCode(): void
    {
        $order = $this->placeOrder(['DEMO-TASSE-01' => 1], 'US', 'Table rate', 'Vorkasse', [
            'billing' => ['first_name' => 'Veronica', 'last_name' => 'Costello', 'street' => '6146 Honey Bluff Parkway', 'zip' => '49628', 'city' => 'Calder', 'region' => 'michigan', 'country' => 'US'],
        ]);
        self::assertSame(['MI', 'US'], [$order['billing_region'], $order['billing_country']]);
        self::assertSame('8.2500', bcadd((string)$order['shipping_tax_rate'], '0', 4), 'the order is taxed with the Michigan rate');
        self::assertNotSame('0.0000', (string)$order['tax_total']);
    }
}
