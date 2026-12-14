<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Unit\Checkout;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;
use WapplerSystems\Commerce\Payment\PaymentMethodRepository;
use WapplerSystems\Commerce\Pricing\Amount;
use WapplerSystems\Commerce\Shipping\ShippingMethodRepository;
use WapplerSystems\Commerce\Tax\TaxCalculator;

/** Tax split of gross and net amounts, free shipping limit, payment fees. */
final class TaxAndFeesTest extends UnitTestCase
{
    #[Test]
    public function splitsGrossAndNetAmounts(): void
    {
        $tax = new TaxCalculator();
        $split = $tax->split(new Amount('108.10'), '8.1', true);
        self::assertSame(['100.00', '8.10'], [$split['net']->toDecimalString(), $split['tax']->toDecimalString()]);
        $split = $tax->split(new Amount('100'), '8.1', false);
        self::assertSame(['108.10', '8.10'], [$split['gross']->toDecimalString(), $split['tax']->toDecimalString()]);
        self::assertSame('0.00', $tax->split(new Amount('50'), '0', true)['tax']->toDecimalString());
    }

    #[Test]
    public function sharesRoundWithoutDrift(): void
    {
        // 10 × 0.10 at 8.1 % must give the tax of 1.00 (0.07), not 10 × the rounded share
        $tax = new TaxCalculator();
        $sum = '0';
        for ($i = 0; $i < 10; $i++) {
            $sum = bcadd($sum, $tax->share(new Amount('0.10'), '8.1', true)['tax']->toDecimalString(), 2);
        }
        self::assertSame('0.07', $sum);
    }

    #[Test]
    public function shippingIsFreeFromTheLimitOn(): void
    {
        self::assertSame('0.0000', (string)ShippingMethodRepository::cost(['price' => '9', 'free_from' => '150'], new Amount('150')));
        self::assertSame('9.0000', (string)ShippingMethodRepository::cost(['price' => '9', 'free_from' => '150'], new Amount('149.99')));
        self::assertSame('9.0000', (string)ShippingMethodRepository::cost(['price' => '9', 'free_from' => null], new Amount('9999')), 'never free');
    }

    #[Test]
    public function percentPaymentFee(): void
    {
        self::assertSame('2.4700', (string)PaymentMethodRepository::fee(['fee' => '2', 'fee_type' => 'percent'], new Amount('123.45')));
    }

    #[Test]
    public function shippingByOrderValue(): void
    {
        // Magento sample table rate: from 0 → 15, from 50 → 10, from 100 → 5
        $method = ['price' => '20', 'value_rates' => "0 = 15\n100 = 5\n50,00 = 10"];
        self::assertSame('15.0000', (string)ShippingMethodRepository::cost($method, new Amount('49.99')));
        self::assertSame('10.0000', (string)ShippingMethodRepository::cost($method, new Amount('50')), 'step reached exactly');
        self::assertSame('5.0000', (string)ShippingMethodRepository::cost($method, new Amount('250')));
        self::assertSame('20.0000', (string)ShippingMethodRepository::cost(['price' => '20', 'value_rates' => '30 = 5'], new Amount('10')), 'below the first step: flat price');
        self::assertSame('0.0000', (string)ShippingMethodRepository::cost($method + ['free_from' => '200'], new Amount('250')), 'free from still wins');
        self::assertSame('19.0000', (string)ShippingMethodRepository::cost($method + ['weight_rates' => '5 = 19'], new Amount('250'), '3'), 'with weight rates the higher price');
        self::assertNull(ShippingMethodRepository::parseRates('50 € = 10', ''), 'unreadable line');
    }

    #[Test]
    public function shippingRestrictedByRegion(): void
    {
        $mainland = ['regions' => '!AK, !HI'];
        $remote = ['regions' => 'AK, Hawaii'];
        self::assertTrue(ShippingMethodRepository::allowsRegion($mainland, 'US', 'Michigan'));
        self::assertFalse(ShippingMethodRepository::allowsRegion($mainland, 'US', 'ak'));
        self::assertTrue(ShippingMethodRepository::allowsRegion($remote, 'US', 'HI'), 'name in the list, code in the address');
        self::assertFalse(ShippingMethodRepository::allowsRegion($remote, 'US', 'MI'));
        self::assertFalse(ShippingMethodRepository::allowsRegion($remote, 'US', ''), 'positive list: an address without region does not match');
        self::assertTrue(ShippingMethodRepository::allowsRegion($mainland, 'US', ''));
        self::assertTrue(ShippingMethodRepository::allowsRegion([], 'US', 'AK'), 'no list: all');
    }
}
