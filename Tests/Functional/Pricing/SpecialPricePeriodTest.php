<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Pricing;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use WapplerSystems\Commerce\Cart\CartService;
use WapplerSystems\Commerce\Cart\CartSession;
use WapplerSystems\Commerce\Checkout\CheckoutCalculator;
use WapplerSystems\Commerce\Checkout\CheckoutData;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Pricing\PriceCalculator;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\Pricing\EventListener\LimitCacheLifetimeBySpecialPrices;
use WapplerSystems\Commerce\ImportExport\ProductImporter;
use WapplerSystems\Commerce\ImportExport\ProductCsv;
use TYPO3\CMS\Frontend\Event\ModifyCacheLifetimeForPageEvent;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Tests for special price periods: inclusive start, exclusive end, open-ended periods,
 * store-specific prices that follow the product period, cache lifetime limiting, and
 * CSV import/export of the period fields.
 */
final class SpecialPricePeriodTest extends CommerceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser();
        // The price calculation can read the site and language from the current frontend request.
        $this->frontendRequest();
    }

    private function setProductSpecial(string $sku, string $specialPrice, int $specialFrom = 0, int $specialTo = 0): void
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product');
        $connection->update(
            'tx_wscommerce_domain_model_product',
            [
                'special_price' => $specialPrice,
                'special_from' => $specialFrom,
                'special_to' => $specialTo,
            ],
            ['uid' => $this->productUid($sku)]
        );
    }

    #[Test]
    public function specialPricePeriodIsAppliedInclusiveFromAndExclusiveTo(): void
    {
        // DEMO-TASSE-01 has a base price of 14.50 in the demo catalog.
        $this->setProductSpecial(
            'DEMO-TASSE-01',
            '9.90',
            strtotime('2026-12-20 00:00'),
            strtotime('2026-12-27 00:00')
        );

        $uid = $this->productUid('DEMO-TASSE-01');
        $calc = $this->get(PriceCalculator::class);
        $rows = new ProductRowRepository($this->getConnectionPool());

        $p = function (string $when) use ($calc, $rows, $uid) {
            return $calc->calculate(
                $rows->findByUid($uid),
                new PriceContext([], '1', new \DateTimeImmutable($when))
            );
        };

        self::assertSame(
            ['14.50', 'base'],
            [
                $p('2026-12-19 23:59')->unitPrice->toDecimalString(),
                $p('2026-12-19 23:59')->source,
            ],
            'before the period: 14.50 base'
        );

        self::assertSame(
            ['9.90', 'special', '14.50'],
            [
                $p('2026-12-20 00:00')->unitPrice->toDecimalString(),
                $p('2026-12-20 00:00')->source,
                $p('2026-12-20 00:00')->regularPrice->toDecimalString(),
            ],
            'from (inclusive): 9.90 special, regular 14.50'
        );

        self::assertSame(
            '14.50',
            $p('2026-12-27 00:00')->unitPrice->toDecimalString(),
            'to (exclusive): back to 14.50'
        );
    }

    #[Test]
    public function openEndedSpecialPricePeriods(): void
    {
        $uid = $this->productUid('DEMO-TASSE-01');
        $calc = $this->get(PriceCalculator::class);
        $rows = new ProductRowRepository($this->getConnectionPool());

        $this->setProductSpecial('DEMO-TASSE-01', '9.90', 0, strtotime('2026-12-27 00:00'));
        $p = function (string $when) use ($calc, $rows, $uid) {
            return $calc->calculate(
                $rows->findByUid($uid),
                new PriceContext([], '1', new \DateTimeImmutable($when))
            )->unitPrice->toDecimalString();
        };

        self::assertSame('9.90', $p('2020-01-01'), 'only "until": special before it');

        $this->setProductSpecial('DEMO-TASSE-01', '9.90', strtotime('2026-12-20 00:00'), 0);
        self::assertSame('9.90', $p('2030-01-01'), 'only "from": open end');
    }

    #[Test]
    public function storeSpecificSpecialPriceFollowsProductPeriod(): void
    {
        $uid = $this->productUid('DEMO-TASSE-01');
        $this->setProductSpecial('DEMO-TASSE-01', '9.90', strtotime('2026-12-20 00:00'), 0);

        $sp = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_siteprice');
        $sp->insert(
            'tx_wscommerce_domain_model_siteprice',
            [
                'product' => $uid,
                'site' => 'main',
                'price' => '16.00',
                'special_price' => '12.00',
                'pid' => 0,
                'tstamp' => time(),
                'crdate' => time(),
            ]
        );

        $calc = $this->get(PriceCalculator::class);
        $rows = new ProductRowRepository($this->getConnectionPool());
        $ps = function (string $when) use ($calc, $rows, $uid) {
            return $calc->calculate(
                $rows->findByUid($uid),
                new PriceContext([], '1', new \DateTimeImmutable($when), 'main')
            )->unitPrice->toDecimalString();
        };

        self::assertSame(
            ['16.00', '12.00'],
            [$ps('2026-12-01'), $ps('2026-12-21')],
            'store special price: before 16.00, within 12.00'
        );
    }

    #[Test]
    public function cacheLifetimeIsLimitedBySpecialPriceStartAndEnd(): void
    {
        $this->setProductSpecial(
            'DEMO-TASSE-01',
            '9.90',
            time() + 600,
            time() + 7200
        );

        $context = new Context();
        $event = new ModifyCacheLifetimeForPageEvent(
            86400,
            $this->site()->getRootPageId(),
            [],
            [],
            $context
        );
        (new LimitCacheLifetimeBySpecialPrices($this->getConnectionPool()))($event);

        self::assertSame(
            true,
            $event->getCacheLifetime() >= 590 && $event->getCacheLifetime() <= 660,
            'cache lifetime limited to the next start (~600 s)'
        );

        $this->setProductSpecial(
            'DEMO-TASSE-01',
            '9.90',
            time() - 600,
            time() + 1200
        );

        $event = new ModifyCacheLifetimeForPageEvent(
            86400,
            $this->site()->getRootPageId(),
            [],
            [],
            $context
        );
        (new LimitCacheLifetimeBySpecialPrices($this->getConnectionPool()))($event);

        self::assertSame(
            true,
            $event->getCacheLifetime() >= 1190 && $event->getCacheLifetime() <= 1260,
            '… within the period: until the end (~1200 s)'
        );
    }

    #[Test]
    public function csvImportParsesSpecialPeriodDatesAndExportsFields(): void
    {
        $timestamp = new \ReflectionMethod(ProductImporter::class, 'timestamp');

        self::assertSame(
            [true, true, null, null],
            [
                $timestamp->invoke(null, '2026-12-20') === strtotime('2026-12-20 00:00'),
                $timestamp->invoke(null, '2026-12-20 08:30') === strtotime('2026-12-20 08:30'),
                $timestamp->invoke(null, '20.12.2026'),
                $timestamp->invoke(null, '2026-13-45'),
            ],
            'import: dates parsed, garbage refused'
        );

        self::assertSame(
            ['special_from', 'special_to'],
            array_values(array_intersect(ProductCsv::FIELDS, ['special_from', 'special_to'])),
            'fields in the CSV'
        );
    }
}