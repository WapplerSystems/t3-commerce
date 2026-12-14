<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Pricing;

use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;
use WapplerSystems\Commerce\Cart\BundleResolver;
use WapplerSystems\Commerce\Pricing\Event\ModifyCalculatedPriceEvent;
use WapplerSystems\Commerce\Pricing\PriceCalculator;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Pricing\SitePriceRepository;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\ProductType\BundleProductType;
use WapplerSystems\Commerce\ProductType\ConfigurableProductType;
use WapplerSystems\Commerce\ProductType\Exception\NotPriceableException;
use WapplerSystems\Commerce\ProductType\Exception\SelectionRequiredException;
use WapplerSystems\Commerce\ProductType\GroupedProductType;
use WapplerSystems\Commerce\ProductType\SimpleProductType;
use WapplerSystems\Commerce\ProductType\VirtualProductType;
use WapplerSystems\Commerce\Promotion\CatalogRuleApplier;
use WapplerSystems\Commerce\Tca\ProductTypeItems;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Prices per product type: base, tier (fixed / percent, per customer group, cheapest wins), special price, the event
 * that lets an ERP override a price, variants of configurable products, display prices of listings.
 * Products T-SIMPLE (89.90, tier ≥ 10 → 79.00, variant of T-CONF), T-CONF, T-GRP from Fixtures/product_types.csv.
 */
final class PriceCalculatorTest extends CommerceTestCase
{
    private const SIMPLE = 9001;
    private const CONFIGURABLE = 9002;
    private const VIRTUAL = 9003;
    private const GROUPED = 9005;

    private ?\Closure $modify = null;
    private PriceCalculator $calculator;
    private ProductRowRepository $rows;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/product_types.csv');
        $test = $this;
        $dispatcher = new class ($test) implements EventDispatcherInterface {
            public function __construct(private PriceCalculatorTest $test) {}
            public function dispatch(object $event): object
            {
                if ($event instanceof ModifyCalculatedPriceEvent) {
                    $this->test->modifyPrice($event);
                }
                return $event;
            }
        };
        $this->calculator = new PriceCalculator($this->getConnectionPool(), $dispatcher, $this->get(CatalogRuleApplier::class), $this->get(SitePriceRepository::class));
        $this->rows = $this->get(ProductRowRepository::class);
    }

    /** @internal called by the test dispatcher */
    public function modifyPrice(ModifyCalculatedPriceEvent $event): void
    {
        if ($this->modify !== null) {
            ($this->modify)($event);
        }
    }

    private function simple(): SimpleProductType
    {
        return new SimpleProductType($this->calculator);
    }

    private function tier(array $fields): int
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_tierprice');
        $connection->insert('tx_wscommerce_domain_model_tierprice', $fields + ['pid' => 1, 'product' => self::SIMPLE]);
        return (int)$connection->lastInsertId();
    }

    #[Test]
    public function registryOffersTheSixProductTypesOnce(): void
    {
        $items = $this->get(ProductTypeItems::class);
        $parameters = ['items' => []];
        $items->addItems($parameters);
        $values = array_column($parameters['items'], 'value');
        sort($values);
        self::assertSame(['bundle', 'configurable', 'downloadable', 'grouped', 'simple', 'virtual'], $values);
        $parameters = ['items' => array_map(static fn(string $v) => ['label' => $v, 'value' => $v], $values)];
        $items->addItems($parameters);
        self::assertCount(6, $parameters['items'], 'no duplicates added to static items');
    }

    #[Test]
    public function basePriceAndTierPriceFromTheQuantity(): void
    {
        $product = $this->rows->findByUid(self::SIMPLE);
        $result = $this->simple()->calculatePrice($product, new PriceContext());
        self::assertSame(['89.9000', 'base', false], [(string)$result->unitPrice, $result->source, $result->isReduced()]);
        $result = $this->simple()->calculatePrice($product, new PriceContext([], '10'));
        self::assertSame(['79.0000', 'tier', '89.9000', true], [(string)$result->unitPrice, $result->source, (string)$result->regularPrice, $result->isReduced()]);
        self::assertSame('89.9000', (string)$this->simple()->calculatePrice($product, new PriceContext([], '9.5'))->unitPrice, 'qty 9.5: no tier');
        self::assertSame('790.0000', (string)$this->simple()->calculatePrice($product, new PriceContext([], '10'))->total());
    }

    #[Test]
    public function groupTierInPercentAndCheapestPriceWins(): void
    {
        $tier = $this->tier(['customer_group' => 9999, 'min_qty' => 1, 'value' => 15, 'value_type' => 'discount']);
        $product = $this->rows->findByUid(self::SIMPLE);
        $result = $this->simple()->calculatePrice($product, new PriceContext([9999]));
        self::assertSame(['76.4150', 'tier'], [(string)$result->unitPrice, $result->source]);
        self::assertSame('76.42', $result->unitPrice->toDecimalString(), 'display rounding');
        self::assertSame('76.4150', (string)$this->simple()->calculatePrice($product, new PriceContext([9999], 10))->unitPrice, '15 % beats 79 at qty 10');
        self::assertSame('89.9000', (string)$this->simple()->calculatePrice($product, new PriceContext([1234]))->unitPrice, 'other group');

        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_tierprice')->update('tx_wscommerce_domain_model_tierprice', ['deleted' => 1], ['uid' => $tier]);
        self::assertSame('89.9000', (string)$this->simple()->calculatePrice($product, new PriceContext([9999]))->unitPrice, 'deleted tier ignored');
    }

    #[Test]
    public function specialPriceCompetesWithTierPrice(): void
    {
        $product = ['special_price' => '85.00'] + $this->rows->findByUid(self::SIMPLE);
        $result = $this->simple()->calculatePrice($product, new PriceContext());
        self::assertSame(['85.0000', 'special'], [(string)$result->unitPrice, $result->source]);
        self::assertSame('79.0000', (string)$this->simple()->calculatePrice($product, new PriceContext([], 10))->unitPrice, 'cheaper wins');
        self::assertSame('base', $this->simple()->calculatePrice(['special_price' => '99'] + $product, new PriceContext())->source, 'special above base ignored');
    }

    #[Test]
    public function eventOverridesThePrice(): void
    {
        $this->modify = static fn(ModifyCalculatedPriceEvent $e) => $e->setResult($e->getResult()->with(new \WapplerSystems\Commerce\Pricing\Amount('50'), 'erp'));
        $result = $this->simple()->calculatePrice($this->rows->findByUid(self::SIMPLE), new PriceContext());
        self::assertSame(['50.0000', 'erp'], [(string)$result->unitPrice, $result->source]);
    }

    #[Test]
    public function configurableIsPricedByItsVariant(): void
    {
        $type = new ConfigurableProductType($this->calculator, $this->rows);
        $parent = $this->rows->findByUid(self::CONFIGURABLE);
        $result = $type->calculatePrice($parent, new PriceContext([], 10), ['variant' => self::SIMPLE]);
        self::assertSame(['79.0000', self::SIMPLE], [(string)$result->unitPrice, $result->priceProduct]);
        self::assertSame([self::SIMPLE], array_column($this->rows->findChildren(self::CONFIGURABLE), 'uid'));
        $display = $type->calculateDisplayPrice($parent, new PriceContext());
        self::assertSame(['89.90', false], [$display?->price, $display?->isFrom], 'display price = cheapest variant');
        self::assertFalse($type->hasOwnStock());
    }

    #[Test]
    public function configurableRefusesMissingForeignAndHiddenVariants(): void
    {
        $type = new ConfigurableProductType($this->calculator, $this->rows);
        $parent = $this->rows->findByUid(self::CONFIGURABLE);
        foreach ([[], ['variant' => self::VIRTUAL]] as $selection) {
            try {
                $type->calculatePrice($parent, new PriceContext(), $selection);
                self::fail('SelectionRequiredException expected for ' . json_encode($selection));
            } catch (SelectionRequiredException) {
            }
        }
        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product')->update('tx_wscommerce_domain_model_product', ['hidden' => 1], ['uid' => self::SIMPLE]);
        $this->expectException(SelectionRequiredException::class);
        try {
            $type->calculatePrice($parent, new PriceContext(), ['variant' => self::SIMPLE]);
        } finally {
            self::assertSame(self::SIMPLE, $this->rows->findByUid(self::SIMPLE, false)['uid'] ?? null, 'the backend still sees the hidden product');
        }
    }

    #[Test]
    public function groupedHasNoPriceAndTypeFlags(): void
    {
        $grouped = new GroupedProductType($this->calculator, $this->rows);
        self::assertFalse($grouped->isDirectlyPurchasable());
        self::assertFalse((new VirtualProductType($this->calculator))->isShippable());
        $this->expectException(NotPriceableException::class);
        $grouped->calculatePrice($this->rows->findByUid(self::GROUPED), new PriceContext());
    }

    #[Test]
    public function bundleDisplayPriceIsTheCheapestRequiredChoice(): void
    {
        $resolver = $this->get(BundleResolver::class);
        $type = new BundleProductType($this->calculator, static fn() => $resolver);
        $bundle = $this->rows->findByUid($this->productUid('DEMO-BUNDLE-ESPRESSO'));
        $display = $type->calculateDisplayPrice($bundle, new PriceContext());
        // 14.90 beans + 3 × 14.50 cups
        self::assertSame(['58.40', true], [$display?->price, $display?->isFrom]);
    }
}
