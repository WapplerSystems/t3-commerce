<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Promotion;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;
use WapplerSystems\Commerce\Cart\CartService;
use WapplerSystems\Commerce\Cart\CartSession;
use WapplerSystems\Commerce\Cart\Exception\CartException;
use WapplerSystems\Commerce\Checkout\CheckoutCalculator;
use WapplerSystems\Commerce\Checkout\CheckoutData;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Order\OrderService;
use WapplerSystems\Commerce\Order\OrderWorkflow;
use WapplerSystems\Commerce\Pricing\PriceCalculator;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\Promotion\CouponUsageService;
use WapplerSystems\Commerce\Promotion\PriceRuleRepository;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Price rules and coupons: catalog rules (percentage, fixed, fixed price, customer groups, categories,
 * stop further, hidden/time-based), cart rules (percentage with min subtotal, fixed coupons, free shipping,
 * category coupons, caps, mixed tax rates) and order placement with coupon usage limits and release.
 */
final class PromotionTest extends CommerceTestCase
{
    private ConnectionPool $connectionPool;
    private PriceCalculator $priceCalculator;
    private ProductRowRepository $productRowRepository;
    private PriceRuleRepository $priceRuleRepository;
    private CartService $cartService;
    private CartSession $cartSession;
    private CheckoutCalculator $checkoutCalculator;
    private OrderService $orderService;
    private int $ruleSorting = 0;
    private array $createdRules = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser();
        $this->connectionPool = $this->get(ConnectionPool::class);
        $this->priceCalculator = $this->get(PriceCalculator::class);
        $this->productRowRepository = new ProductRowRepository($this->connectionPool);
        $this->priceRuleRepository = $this->get(PriceRuleRepository::class);
        $this->cartService = $this->get(CartService::class);
        $this->cartSession = $this->get(CartSession::class);
        $this->checkoutCalculator = $this->get(CheckoutCalculator::class);
        $this->orderService = $this->get(OrderService::class);
    }

    private function clearPriceRuleCache(): void
    {
        (function () {
            $this->cache = [];
        })->call($this->priceRuleRepository);
    }

    private function insertRule(array $row, array $categoryTitles = []): int
    {
        $folder = (int)self::$demo['folder'];
        $row = array_merge([
            'pid' => $folder,
            'sorting' => ++$this->ruleSorting * 10,
            'tstamp' => time(),
            'crdate' => time(),
            'title' => 'Test',
            'rule_type' => 'catalog',
            'action_type' => 'percent',
        ], $row);
        $this->connectionPool->getConnectionForTable('tx_wscommerce_domain_model_pricerule')
            ->insert('tx_wscommerce_domain_model_pricerule', $row);
        $uid = (int)$this->connectionPool->getConnectionForTable('tx_wscommerce_domain_model_pricerule')
            ->lastInsertId('tx_wscommerce_domain_model_pricerule');
        foreach ($categoryTitles as $title) {
            $categoryUid = $this->categoryUid($title);
            $mmConnection = $this->connectionPool->getConnectionForTable('sys_category_record_mm');
            $mmConnection->insert('sys_category_record_mm', [
                'uid_local' => $categoryUid,
                'uid_foreign' => $uid,
                'tablenames' => 'tx_wscommerce_domain_model_pricerule',
                'fieldname' => 'categories',
            ]);
        }
        $this->createdRules[] = $uid;
        return $uid;
    }

    private function clearRules(): void
    {
        $ruleConnection = $this->connectionPool->getConnectionForTable('tx_wscommerce_domain_model_pricerule');
        $mmConnection = $this->connectionPool->getConnectionForTable('sys_category_record_mm');
        $usageConnection = $this->connectionPool->getConnectionForTable('tx_wscommerce_coupon_usage');
        foreach ($this->createdRules as $uid) {
            $ruleConnection->delete('tx_wscommerce_domain_model_pricerule', ['uid' => $uid]);
            $mmConnection->delete('sys_category_record_mm', [
                'uid_foreign' => $uid,
                'tablenames' => 'tx_wscommerce_domain_model_pricerule',
            ]);
            $usageConnection->delete('tx_wscommerce_coupon_usage', ['rule' => $uid]);
        }
        $this->createdRules = [];
        $this->clearPriceRuleCache();
    }

    private function categoryUid(string $title): int
    {
        return (int)$this->connectionPool->getConnectionForTable('sys_category')
            ->select(['uid'], 'sys_category', ['title' => $title, 'deleted' => 0])
            ->fetchOne();
    }

    private function price(string $sku, array $groups = []): object
    {
        $product = $this->productRowRepository->findByUid($this->productUid($sku));
        return $this->priceCalculator->calculate($product, new PriceContext($groups));
    }

    private function initCart(): void
    {
        $this->cartSession->initialize($this->frontendRequest('kasse'));
    }

    private function addToCart(string $sku, int $quantity): void
    {
        $this->cartService->add($this->productUid($sku), $quantity);
    }

    private function checkoutData(string $coupon = '', array $extra = [], string $country = 'CH', string $email = 'test@example.org'): CheckoutData
    {
        $data = array_merge([
            'email' => $email,
            'terms' => 1,
            'shipping_same' => 1,
            'shipping_method' => $this->methodUid('tx_wscommerce_domain_model_shippingmethod', 'Paket Economy'),
            'payment_method' => $this->methodUid('tx_wscommerce_domain_model_paymentmethod', 'Rechnung'),
            'billing' => [
                'first_name' => 'Max',
                'last_name' => 'Test',
                'street' => 'Weg 1',
                'zip' => '8000',
                'city' => 'Zürich',
                'country' => $country,
            ],
        ], $extra);
        if ($coupon !== '') {
            $data['coupon'] = $coupon;
        }
        return CheckoutData::fromArray($data);
    }

    private function calculateSummary(string $coupon = '', array $groups = [], array $extra = []): object
    {
        $data = $this->checkoutData($coupon, $extra);
        $settings = CheckoutSettings::fromSite($this->site());
        $language = $this->site()->getDefaultLanguage();
        return $this->checkoutCalculator->calculate($data, $settings, new PriceContext($groups), $language);
    }

    private function taxSum(object $sum): string
    {
        return number_format(
            array_sum(array_map(fn($line) => (float)$line['tax'], $sum->lineTaxes))
            + (float)$sum->shippingTax
            + (float)$sum->paymentTax,
            2,
            '.',
            ''
        );
    }

    private function lineUidBySku(object $sum, string $sku): int
    {
        foreach ($sum->cart->lines as $line) {
            if ($line->sku === $sku) {
                return $line->uid;
            }
        }
        return 0;
    }

    private function couponUsageCount(int $ruleUid, int $orderUid = 0): array
    {
        $ruleConnection = $this->connectionPool->getConnectionForTable('tx_wscommerce_domain_model_pricerule');
        $timesUsed = (int)$ruleConnection
            ->select(['times_used'], 'tx_wscommerce_domain_model_pricerule', ['uid' => $ruleUid])
            ->fetchOne();
        $where = ['rule' => $ruleUid, 'released' => 0] + ($orderUid > 0 ? ['order_uid' => $orderUid] : []);
        $usage = $this->connectionPool->getConnectionForTable('tx_wscommerce_coupon_usage')->count('*', 'tx_wscommerce_coupon_usage', $where);
        return [$timesUsed, $usage];
    }

    // ==================== Catalog rules ====================

    #[Test]
    public function catalogPercentageRuleCheapestWinsAndStopFurther(): void
    {
        $this->clearPriceRuleCache();
        // no rule
        $p = $this->price('DEMO-SHIRT-01');
        self::assertSame(['49.00', 'base'], [$p->unitPrice->toDecimalString(), $p->source], 'no rule: shirt 49');

        $rule10 = $this->insertRule(['title' => '10 %', 'discount' => '10']);
        $this->clearPriceRuleCache();
        $p = $this->price('DEMO-SHIRT-01');
        self::assertSame(
            ['44.10', 'rule', '49.00', true],
            [$p->unitPrice->toDecimalString(), $p->source, $p->regularPrice->toDecimalString(), $p->isReduced()],
            '10 % for everybody: 44.10, source rule, regular 49'
        );

        $this->insertRule(['title' => 'Club 50 %', 'discount' => '50', 'customer_groups' => '999']);
        $this->clearPriceRuleCache();
        self::assertSame('44.10', $this->price('DEMO-SHIRT-01')->unitPrice->toDecimalString(), 'group rule: guest keeps 44.10');
        self::assertSame('24.50', $this->price('DEMO-SHIRT-01', [999])->unitPrice->toDecimalString(), 'group rule: member gets 24.50 (cheapest wins)');

        $this->connectionPool->getConnectionForTable('tx_wscommerce_domain_model_pricerule')
            ->update('tx_wscommerce_domain_model_pricerule', ['stop_further' => 1], ['uid' => $rule10]);
        $this->clearPriceRuleCache();
        self::assertSame('44.10', $this->price('DEMO-SHIRT-01', [999])->unitPrice->toDecimalString(), 'stop further: member stays at 44.10');
    }

    #[Test]
    public function catalogGuestOnlyRule(): void
    {
        $this->clearPriceRuleCache();
        $this->insertRule(['title' => 'Gäste', 'discount' => '20', 'customer_groups' => '-1']);
        $this->clearPriceRuleCache();
        self::assertSame(
            ['39.20', '49.00'],
            [$this->price('DEMO-SHIRT-01')->unitPrice->toDecimalString(), $this->price('DEMO-SHIRT-01', [5])->unitPrice->toDecimalString()],
            'guest-only rule: guest 39.20, member 49'
        );
    }

    #[Test]
    public function catalogFixedDiscountAndFixedPrice(): void
    {
        // fixed discount
        $this->clearPriceRuleCache();
        $this->insertRule(['title' => 'fix', 'action_type' => 'fixed', 'discount' => '5']);
        $this->clearPriceRuleCache();
        self::assertSame('44.00', $this->price('DEMO-SHIRT-01')->unitPrice->toDecimalString(), 'fixed 5 off: 44.00');

        $this->clearRules();

        // fixed price via SKU condition (case-insensitive)
        $this->insertRule(['title' => 'Festpreis', 'action_type' => 'fixed_price', 'discount' => '30', 'skus' => "demo-shirt-01\nXY"]);
        $this->clearPriceRuleCache();
        self::assertSame(
            ['30.00', '69.00'],
            [$this->price('DEMO-SHIRT-01')->unitPrice->toDecimalString(), $this->price('DEMO-MUEHLE-01')->unitPrice->toDecimalString()],
            'fixed price via SKU condition (case-insensitive): 30, grinder 69 (special price)'
        );
    }

    #[Test]
    public function catalogCategoryRuleAndInvalidRulesIgnored(): void
    {
        $this->clearPriceRuleCache();
        $this->insertRule(['title' => 'Kleider', 'discount' => '25'], ['Bekleidung']);
        $this->clearPriceRuleCache();
        self::assertSame(
            ['141.75', '69.00'],
            [$this->price('DEMO-JACKE-SCHWARZ-M')->unitPrice->toDecimalString(), $this->price('DEMO-MUEHLE-01')->unitPrice->toDecimalString()],
            'category rule: variant of the jacket 189 → 141.75 (parent category), grinder 69 (special price)'
        );

        $this->insertRule(['title' => 'hidden', 'discount' => '90', 'hidden' => 1]);
        $this->insertRule(['title' => 'future', 'discount' => '90', 'starttime' => time() + 3600]);
        $this->insertRule(['title' => 'past', 'discount' => '90', 'endtime' => time() - 60]);
        $this->clearPriceRuleCache();
        self::assertSame('69.00', $this->price('DEMO-MUEHLE-01')->unitPrice->toDecimalString(), 'hidden / not started / ended rules ignored');
    }

    // ==================== Cart rules ====================

    #[Test]
    public function cartPercentageRuleWithMinSubtotal(): void
    {
        $this->initCart();
        $this->addToCart('DEMO-SHIRT-01', 2);
        $this->clearPriceRuleCache();

        $rule = $this->insertRule(['rule_type' => 'cart', 'title' => '10 % ab 50', 'discount' => '10', 'min_subtotal' => '50']);
        $this->clearPriceRuleCache();

        $sum = $this->calculateSummary();
        self::assertSame(
            ['98.00', '9.80', '9.00', '97.20'],
            [$sum->goodsTotal, $sum->discountTotal(), $sum->shippingCost, $sum->grandTotal],
            'cart 10 %: 98 − 9.80 + 9 = 97.20'
        );
        self::assertSame(
            ['7.28', '7.28'],
            [$sum->taxTotal, $this->taxSum($sum)],
            'tax on discounted base: 8.1 % of 97.20 incl. = 7.28'
        );

        $this->connectionPool->getConnectionForTable('tx_wscommerce_domain_model_pricerule')
            ->update('tx_wscommerce_domain_model_pricerule', ['min_subtotal' => '200'], ['uid' => $rule]);
        $this->clearPriceRuleCache();
        self::assertSame('0.00', $this->calculateSummary()->discountTotal(), 'min subtotal not reached: no discount');
    }

    #[Test]
    public function cartFixedCouponAndFreeShippingCoupon(): void
    {
        $this->initCart();
        $this->addToCart('DEMO-SHIRT-01', 2);
        $this->clearPriceRuleCache();

        $save20 = $this->insertRule(['rule_type' => 'cart', 'title' => 'Gutschein 20', 'action_type' => 'fixed', 'discount' => '20', 'coupon_code' => 'SAVE20', 'uses_total' => 1]);
        $this->clearPriceRuleCache();

        self::assertSame('0.00', $this->calculateSummary()->discountTotal(), 'coupon rule without code: nothing');

        $sum = $this->calculateSummary(' save20 ');
        self::assertSame(
            ['20.00', 'SAVE20', '', '87.00'],
            [$sum->discountTotal(), $sum->discount->couponCode, $sum->discount->couponError, $sum->grandTotal],
            'coupon (any case, trimmed): 20 off'
        );
        self::assertSame('invalid', $this->calculateSummary('NOPE')->discount->couponError, 'wrong code: invalid');

        $this->insertRule(['rule_type' => 'cart', 'title' => 'Gratisversand', 'action_type' => 'fixed', 'discount' => '0', 'free_shipping' => 1, 'coupon_code' => 'FREESHIP']);
        $this->clearPriceRuleCache();

        $sum = $this->calculateSummary('FREESHIP');
        self::assertSame(
            ['0.00', '98.00', '', ['0.00']],
            [$sum->shippingCost, $sum->grandTotal, $sum->discount->couponError, array_unique(array_column($sum->shippingMethods, 'cost'))],
            'free shipping coupon: 98 + 0'
        );
    }

    #[Test]
    public function cartCategoryCouponLineDiscounts(): void
    {
        $this->initCart();
        $this->addToCart('DEMO-SHIRT-01', 2);
        $this->clearPriceRuleCache();

        $this->insertRule(['rule_type' => 'cart', 'title' => 'Nur Downloads', 'discount' => '50', 'coupon_code' => 'DIGI'], ['Digitale Medien']);
        $this->clearPriceRuleCache();

        self::assertSame('not_applicable', $this->calculateSummary('DIGI')->discount->couponError, 'category coupon on a cart without such lines: not applicable');

        $this->addToCart('DEMO-VIDEO-MILCH', 1);
        $sum = $this->calculateSummary('DIGI');
        self::assertSame(
            ['29.50', ''],
            [$sum->discountTotal(), $sum->discount->couponError],
            'category coupon: 50 % of the video only (29.50)'
        );

        $videoLineUid = $this->lineUidBySku($sum, 'DEMO-VIDEO-MILCH');
        $shirtLineUid = $this->lineUidBySku($sum, 'DEMO-SHIRT-01');
        self::assertSame(
            [false, '29.50'],
            [
                isset($sum->discount->lineDiscounts[$shirtLineUid]),
                $sum->discount->lineDiscounts[$videoLineUid]->toDecimalString(),
            ],
            'discount sits on the video line only'
        );
    }

    #[Test]
    public function cartCouponMaxDiscountAndDiscountNeverAboveGoods(): void
    {
        $this->initCart();
        $this->addToCart('DEMO-SHIRT-01', 2);
        $this->addToCart('DEMO-VIDEO-MILCH', 1);
        $this->clearPriceRuleCache();

        $this->insertRule(['rule_type' => 'cart', 'title' => 'max 5', 'discount' => '50', 'max_discount' => '5', 'coupon_code' => 'MAX5']);
        $this->clearPriceRuleCache();
        self::assertSame('5.00', $this->calculateSummary('MAX5')->discountTotal(), 'max discount caps 50 % at 5');

        $this->clearRules();

        $this->insertRule(['rule_type' => 'cart', 'title' => 'too much', 'action_type' => 'fixed', 'discount' => '1000', 'coupon_code' => 'BIG']);
        $this->clearPriceRuleCache();
        $sum = $this->calculateSummary('BIG');
        self::assertSame(
            ['157.00', '0.00', '0.00'],
            [$sum->discountTotal(), $sum->grandTotal, $sum->taxTotal],
            'discount never above the goods: 157 off (shipping free from 150 on the goods)'
        );
    }

    #[Test]
    public function cartFixedCouponOnMixedTaxRates(): void
    {
        $this->initCart();
        $this->addToCart('DEMO-SHIRT-01', 2);
        $this->addToCart('DEMO-VIDEO-MILCH', 1);
        $this->clearPriceRuleCache();

        $this->connectionPool->getConnectionForTable('tx_wscommerce_domain_model_product')
            ->update('tx_wscommerce_domain_model_product', ['tax_class' => 'reduced'], ['uid' => $this->productUid('DEMO-VIDEO-MILCH')]);

        $this->insertRule(['rule_type' => 'cart', 'title' => '10 fix', 'action_type' => 'fixed', 'discount' => '10', 'coupon_code' => 'TEN']);
        $this->clearPriceRuleCache();

        $sum = $this->calculateSummary('TEN');
        $shirtLineUid = $this->lineUidBySku($sum, 'DEMO-SHIRT-01');
        $videoLineUid = $this->lineUidBySku($sum, 'DEMO-VIDEO-MILCH');
        $shares = array_map(fn($amount) => $amount->toDecimalString(), $sum->discount->lineDiscounts);

        self::assertSame(
            ['6.24', '3.76'],
            [$shares[$shirtLineUid], $shares[$videoLineUid]],
            '10 spread 98:59 → 6.24 + 3.76'
        );
        self::assertSame(
            [['rate' => '2.6', 'amount' => '1.40'], ['rate' => '8.1', 'amount' => '6.88']],
            $sum->taxLines,
            'tax per rate on discounted bases: 8.1 % of 91.76, 2.6 % of 55.24'
        );
        self::assertSame($this->taxSum($sum), $sum->taxTotal, 'line shares add up');
    }

    // ==================== Order with coupon ====================

    #[Test]
    public function orderWithCouponStoresDataAndUsage(): void
    {
        $this->initCart();
        $this->addToCart('DEMO-SHIRT-01', 1);
        $this->clearPriceRuleCache();

        $save20 = $this->insertRule(['rule_type' => 'cart', 'title' => 'Gutschein 20', 'action_type' => 'fixed', 'discount' => '20', 'coupon_code' => 'SAVE20', 'uses_total' => 1]);
        $this->clearPriceRuleCache();

        $d = $this->checkoutData('SAVE20');
        $settings = CheckoutSettings::fromSite($this->site());
        $language = $this->site()->getDefaultLanguage();
        $sum = $this->checkoutCalculator->calculate($d, $settings, new PriceContext(), $language, false);
        $order = $this->orderService->place($d, $sum, $settings, $this->site(), $language, 0)['order'];

        self::assertSame(
            ['20.00', 'SAVE20', 'Gutschein 20'],
            [$order['discount_total'], $order['coupon_code'], json_decode($order['discounts'], true)[0]['title']],
            'order stores discount, code, snapshot'
        );

        $item = $this->connectionPool->getConnectionForTable('tx_wscommerce_order_item')
            ->select(['discount_amount', 'tax_amount'], 'tx_wscommerce_order_item', ['order_uid' => $order['uid']])
            ->fetchAssociative();
        self::assertSame(
            ['20.0000', '2.1700'],
            [(string)$item['discount_amount'], (string)$item['tax_amount']],
            'item: discount share 20, tax of 29 (2.17)'
        );

        self::assertSame([1, 1], $this->couponUsageCount($save20), 'usage booked');

        // used up for next customer
        $this->clearPriceRuleCache();
        $this->initCart();
        $this->addToCart('DEMO-SHIRT-01', 1);
        self::assertSame('used_up', $this->calculateSummary('SAVE20')->discount->couponError, 'used up for the next customer');

        // release
        $this->get(CouponUsageService::class)->release((int)$order['uid']);
        $this->clearPriceRuleCache();
        $stale = $this->calculateSummary('SAVE20');
        self::assertSame(['', [0, 0]], [$stale->discount->couponError, $this->couponUsageCount($save20)], 'released → free again');

        // simulate someone else used it before the stale order is placed
        $this->connectionPool->getConnectionForTable('tx_wscommerce_coupon_usage')
            ->update('tx_wscommerce_coupon_usage', ['released' => 0], ['order_uid' => $order['uid']]);
        $this->connectionPool->getConnectionForTable('tx_wscommerce_domain_model_pricerule')
            ->update('tx_wscommerce_domain_model_pricerule', ['times_used' => 1], ['uid' => $save20]);

        $orderCountBefore = (int)$this->connectionPool->getConnectionForTable('tx_wscommerce_order')
            ->count('uid', 'tx_wscommerce_order', []);
        $reason = null;
        try {
            $this->orderService->place($d, $stale, $settings, $this->site(), $language, 0);
        } catch (CartException $e) {
            $reason = $e->reason;
        }
        $orderCountAfter = (int)$this->connectionPool->getConnectionForTable('tx_wscommerce_order')
            ->count('uid', 'tx_wscommerce_order', []);
        self::assertSame(
            ['coupon_used_up', $orderCountBefore],
            [$reason, $orderCountAfter],
            'race: second order with the last use refused, nothing written'
        );

        // cancel gives the use back
        $this->get(OrderWorkflow::class)->change((int)$order['uid'], 'status', 'canceled', $GLOBALS['BE_USER'], '', false, '', 'new');
        self::assertSame([0, 0], $this->couponUsageCount($save20), 'cancel gives the use back');

        // no double release on payment failed
        $this->get(OrderWorkflow::class)->change((int)$order['uid'], 'payment_status', 'failed', $GLOBALS['BE_USER'], '', false, '', 'pending');
        self::assertSame([0, 0], $this->couponUsageCount($save20), 'no double release');
    }

    #[Test]
    public function couponPerCustomerLimit(): void
    {
        $this->initCart();
        $this->addToCart('DEMO-SHIRT-01', 1);
        $this->clearPriceRuleCache();

        $save20 = $this->insertRule(['rule_type' => 'cart', 'title' => 'Gutschein 20', 'action_type' => 'fixed', 'discount' => '20', 'coupon_code' => 'SAVE20', 'uses_total' => 0, 'uses_per_customer' => 1]);
        $this->clearPriceRuleCache();

        // place an order with the coupon for test@example.org
        $d = $this->checkoutData('SAVE20', [], 'CH', 'test@example.org');
        $settings = CheckoutSettings::fromSite($this->site());
        $language = $this->site()->getDefaultLanguage();
        $sum = $this->checkoutCalculator->calculate($d, $settings, new PriceContext(), $language, false);
        $this->orderService->place($d, $sum, $settings, $this->site(), $language, 0);

        $this->clearPriceRuleCache();
        $this->initCart();
        $this->addToCart('DEMO-SHIRT-01', 1);

        // same email used up
        $dSame = $this->checkoutData('SAVE20', [], 'CH', 'test@example.org');
        $same = $this->checkoutCalculator->calculate($dSame, $settings, new PriceContext(), $language);
        // other email free
        $dOther = $this->checkoutData('SAVE20', [], 'CH', 'other@example.org');
        $other = $this->checkoutCalculator->calculate($dOther, $settings, new PriceContext(), $language);

        self::assertSame(
            ['used_up', ''],
            [$same->discount->couponError, $other->discount->couponError],
            'per customer: same e-mail used up, other e-mail free'
        );
    }
}