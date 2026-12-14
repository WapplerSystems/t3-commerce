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
}
