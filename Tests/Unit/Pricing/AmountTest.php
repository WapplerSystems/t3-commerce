<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Unit\Pricing;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;
use WapplerSystems\Commerce\Pricing\Amount;
use WapplerSystems\Commerce\Pricing\DisplayPrice;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Pricing\PriceResult;

/** Decimal arithmetic without floats, commercial rounding, display prices. */
final class AmountTest extends UnitTestCase
{
    #[Test]
    public function arithmeticIsExact(): void
    {
        self::assertSame('0.3000', (string)(new Amount('0.1'))->add(new Amount('0.2')));
        self::assertSame('76.4150', (string)(new Amount('89.9'))->percentOff('15'));
        self::assertSame('0.0000', (string)(new Amount('10'))->percentOff('120'), 'more than 100 % → 0');
        self::assertSame('224.7500', (string)(new Amount('89.9'))->multiply('2.5'));
    }

    #[Test]
    public function roundsHalfUpWithoutNegativeZero(): void
    {
        self::assertSame('76.42', (new Amount('76.415'))->toDecimalString());
        self::assertSame('-1.01', (new Amount('-1.005'))->toDecimalString());
        self::assertSame('0.00', (new Amount('-0.001'))->toDecimalString());
    }

    #[Test]
    public function rejectsDecimalCommaAndQuantityZero(): void
    {
        try {
            new Amount('1,5');
            self::fail('decimal comma accepted');
        } catch (\InvalidArgumentException) {
        }
        $this->expectException(\InvalidArgumentException::class);
        new PriceContext([], 0);
    }

    #[Test]
    public function lowestDisplayPrice(): void
    {
        $lowest = DisplayPrice::lowest([
            new PriceResult(new Amount('10'), new Amount('12'), 'special'),
            new PriceResult(new Amount('11'), new Amount('11'), 'base'),
        ]);
        self::assertSame(['10.00', '12.00', true, true], [$lowest->price, $lowest->regularPrice, $lowest->isFrom, $lowest->isReduced]);
        self::assertNull(DisplayPrice::lowest([]));
    }
}
