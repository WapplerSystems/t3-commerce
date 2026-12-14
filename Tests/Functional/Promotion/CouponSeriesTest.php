<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Promotion;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use WapplerSystems\Commerce\Cart\CartService;
use WapplerSystems\Commerce\Cart\CartSession;
use WapplerSystems\Commerce\Cart\Exception\CartException;
use WapplerSystems\Commerce\Checkout\CheckoutCalculator;
use WapplerSystems\Commerce\Checkout\CheckoutData;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Order\OrderService;
use WapplerSystems\Commerce\Order\OrderWorkflow;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Promotion\CouponGenerator;
use WapplerSystems\Commerce\Promotion\PriceRuleRepository;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Coupon series: generated codes, validation, application as cart rules, usage limits (per code and per rule),
 * race conditions, cancellation release and DataHandler generation with uniqueness.
 */
final class CouponSeriesTest extends CommerceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser();
    }

    /**
     * Clears the internal cache of PriceRuleRepository; the script does this before each discount lookup
     * after rule/coupon modifications.
     */
    private function resetPriceRuleCache(): void
    {
        $repo = $this->get(PriceRuleRepository::class);
        (fn() => $this->cache = [])->call($repo);
    }

    /**
     * Inserts a price rule and optional category relations.
     */
    private function createRule(array $overrides, array $categories = []): int
    {
        static $sorting = 0;
        $conn = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_pricerule');
        $data = array_merge([
            'pid' => self::$demo['folder'],
            'sorting' => ++$sorting * 10,
            'tstamp' => time(),
            'crdate' => time(),
            'title' => 'Test',
            'rule_type' => 'catalog',
            'action_type' => 'percent',
        ], $overrides);
        $conn->insert('tx_wscommerce_domain_model_pricerule', $data);
        $uid = (int)$conn->lastInsertId();
        foreach ($categories as $cat) {
            $this->getConnectionPool()->getConnectionForTable('sys_category_record_mm')->insert(
                'sys_category_record_mm',
                [
                    'uid_local' => $cat,
                    'uid_foreign' => $uid,
                    'tablenames' => 'tx_wscommerce_domain_model_pricerule',
                    'fieldname' => 'categories',
                ]
            );
        }
        return $uid;
    }

    /**
     * Creates the two rules used in the script (series with generated codes and plain with single code)
     * and generates the initial 200 codes.
     *
     * @return array{series: int, plain: int, codes: list<string>, folder: int}
     */
    private function createSeriesRuleAndCodes(int $count = 200): array
    {
        $series = $this->createRule([
            'title' => 'Serie 15 %',
            'rule_type' => 'cart',
            'discount' => '15',
            'generated_codes' => 1,
            'coupon_code' => 'LEFTOVER',
            'action_type' => 'percent',
        ]);
        $plain = $this->createRule([
            'title' => 'Kein Serie',
            'rule_type' => 'cart',
            'discount' => '5',
            'coupon_code' => 'PLAIN5',
            'action_type' => 'percent',
        ]);
        $gen = $this->get(CouponGenerator::class);
        $codes = $gen->generate($series, $count, 8, ' xm as-', 1);
        return ['series' => $series, 'plain' => $plain, 'codes' => $codes, 'folder' => self::$demo['folder']];
    }

    /**
     * Builds a CheckoutData instance with Paket Economy and Rechnung methods, matching the script.
     */
    private function buildCheckoutData(string $country = 'CH', bool $same = true, array $extra = []): CheckoutData
    {
        $shipUid = $this->methodUid('tx_wscommerce_domain_model_shippingmethod', 'Paket Economy');
        $payUid = $this->methodUid('tx_wscommerce_domain_model_paymentmethod', 'Rechnung');
        $data = [
            'email' => 'test@example.org',
            'terms' => 1,
            'shipping_same' => $same ? 1 : 0,
            'shipping_method' => $shipUid,
            'payment_method' => $payUid,
            'billing' => [
                'first_name' => 'Max',
                'last_name' => 'Test',
                'street' => 'Weg 1',
                'zip' => '8000',
                'city' => 'Zürich',
                'country' => $country,
            ],
        ];
        return CheckoutData::fromArray($extra + $data);
    }

    /**
     * Calculates the discount summary for a given coupon code and email, after resetting the rule cache.
     *
     * @return array{couponError: string, total: string, couponRule: int|null, couponId: int|null, couponCode: string}
     */
    private function discountFields(string $code, string $email = 'test@example.org'): array
    {
        $this->resetPriceRuleCache();
        $checkout = $this->buildCheckoutData('CH', true, ['coupon' => $code, 'email' => $email]);
        $calculator = $this->get(CheckoutCalculator::class);
        $settings = CheckoutSettings::fromSite($this->site());
        $context = new PriceContext();
        $language = $this->site()->getDefaultLanguage();
        $summary = $calculator->calculate($checkout, $settings, $context, $language, false);
        $discount = $summary->discount;
        return [
            'couponError' => $discount->couponError,
            'total' => $discount->total->toDecimalString(),
            'couponRule' => $discount->couponRule,
            'couponId' => $discount->couponId,
            'couponCode' => $discount->couponCode,
        ];
    }

    /**
     * Returns the class name of the exception thrown by the callable, or null if no exception.
     */
    private function exceptionClass(callable $fn): ?string
    {
        try {
            $fn();
            return null;
        } catch (\Throwable $e) {
            return $e::class;
        }
    }

    /**
     * Reads a coupon row by its code (including hidden/deleted).
     */
    private function couponRow(string $code): array|false
    {
        return $this->row('tx_wscommerce_domain_model_coupon', ['code' => $code]);
    }

    /**
     * Initializes a fresh guest session and sets the frontend request.
     */
    private function initializeGuestSession(): void
    {
        $session = $this->get(CartSession::class);
        $session->initialize($this->frontendRequest('kasse'));
    }

    #[Test]
    public function generatedCodesAreValidAndStored(): void
    {
        $this->frontendRequest('kasse');
        $data = $this->createSeriesRuleAndCodes();
        $series = $data['series'];
        $plain = $data['plain'];
        $codes = $data['codes'];
        $folder = self::$demo['folder'];

        $gen = $this->get(CouponGenerator::class);

        $this->assertSame(
            \InvalidArgumentException::class,
            $this->exceptionClass(fn() => $gen->generate($plain, 3)),
            'generator refuses rule without generated_codes'
        );

        $this->assertSame(
            [\InvalidArgumentException::class, \InvalidArgumentException::class],
            [
                $this->exceptionClass(fn() => $gen->generate($series, 0)),
                $this->exceptionClass(fn() => $gen->generate($series, 10001)),
            ],
            'generator refuses count 0 / > max'
        );

        $this->assertSame(
            [200, 200],
            [count($codes), count(array_unique($codes))],
            '200 codes, unique'
        );

        $validCodes = count(array_filter($codes, fn($c) => preg_match('/^XMAS-[ABCDEFGHJKMNPQRSTUVWXYZ23456789]{8}$/', $c) === 1));
        $this->assertSame(
            200,
            $validCodes,
            'prefix normalized (spaces gone, upper), 8 random chars from safe alphabet'
        );

        $firstCoupon = $this->couponRow($codes[0]);
        $this->assertSame(
            [$series, $folder, 1],
            [(int)$firstCoupon['rule'], (int)$firstCoupon['pid'], (int)$firstCoupon['uses_total']],
            'rows stored with rule/pid/uses'
        );

        $this->assertSame(
            [true, true, false],
            [
                $gen->isTaken(strtolower($codes[5])),
                $gen->isTaken('plain5'),
                $gen->isTaken('FREE-XYZ'),
            ],
            'isTaken: generated + single rule code'
        );
    }

    #[Test]
    public function cartAppliesGeneratedAndSingleCodesWithValidityChecks(): void
    {
        $this->frontendRequest('kasse');
        $data = $this->createSeriesRuleAndCodes();
        $series = $data['series'];
        $codes = $data['codes'];

        $this->initializeGuestSession();
        $cart = $this->get(CartService::class);
        $cart->add($this->productUid('DEMO-SHIRT-01'), 2);

        $discount = $this->discountFields(strtolower($codes[0]));
        $couponUid = (int)$this->couponRow($codes[0])['uid'];
        $this->assertSame(
            ['', '14.70', $series, $couponUid, $codes[0]],
            [$discount['couponError'], $discount['total'], $discount['couponRule'], $discount['couponId'], $discount['couponCode']],
            'generated code (lower case) applies: 15 % of 98 = 14.70, couponId set'
        );

        $this->assertSame(
            'invalid',
            $this->discountFields('LEFTOVER')['couponError'],
            'the leftover single code of a series rule does not apply'
        );

        $this->assertSame(
            'invalid',
            $this->discountFields('XMAS-NOPE1234')['couponError'],
            'unknown code invalid'
        );

        $plainDiscount = $this->discountFields('PLAIN5');
        $this->assertSame(
            ['', '4.90', null],
            [$plainDiscount['couponError'], $plainDiscount['total'], $plainDiscount['couponId']],
            'single-code rule still works, couponId null'
        );

        $couponConn = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_coupon');
        $couponConn->update('tx_wscommerce_domain_model_coupon', ['hidden' => 1], ['code' => $codes[1]]);
        $this->assertSame(
            'invalid',
            $this->discountFields($codes[1])['couponError'],
            'disabled code invalid'
        );
        $couponConn->update('tx_wscommerce_domain_model_coupon', ['hidden' => 0], ['code' => $codes[1]]);

        $ruleConn = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_pricerule');
        $ruleConn->update('tx_wscommerce_domain_model_pricerule', ['hidden' => 1], ['uid' => $series]);
        $this->assertSame(
            'invalid',
            $this->discountFields($codes[0])['couponError'],
            'code of a disabled rule invalid'
        );
        $ruleConn->update('tx_wscommerce_domain_model_pricerule', ['hidden' => 0, 'min_subtotal' => '500'], ['uid' => $series]);

        $this->assertSame(
            'not_applicable',
            $this->discountFields($codes[0])['couponError'],
            'min subtotal not reached: not_applicable'
        );
        $ruleConn->update('tx_wscommerce_domain_model_pricerule', ['min_subtotal' => null], ['uid' => $series]);
    }

    #[Test]
    public function orderPlacementTracksUsageAndEnforcesLimits(): void
    {
        $this->frontendRequest('kasse');
        $data = $this->createSeriesRuleAndCodes();
        $series = $data['series'];
        $codes = $data['codes'];
        $couponConn = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_coupon');
        $ruleConn = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_pricerule');
        $usageConn = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_coupon_usage');
        $orderConn = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order');

        $order = $this->placeOrder(
            ['DEMO-SHIRT-01' => 2],
            'CH',
            'Paket Economy',
            'Rechnung',
            ['coupon' => $codes[0], 'email' => 'test@example.org']
        );
        $orderUid = (int)$order['uid'];

        $usage = $usageConn->select(['coupon', 'coupon_code'], 'tx_wscommerce_coupon_usage', ['order_uid' => $orderUid])->fetchAssociative();
        $couponUid0 = (int)$this->couponRow($codes[0])['uid'];
        $this->assertSame(
            ['14.70', $codes[0], $couponUid0, $codes[0]],
            [$order['discount_total'], $order['coupon_code'], (int)$usage['coupon'], $usage['coupon_code']],
            'order: discount, code, usage row with coupon uid'
        );

        $this->assertSame(
            [1, 1],
            [(int)$this->couponRow($codes[0])['times_used'], (int)$ruleConn->select(['times_used'], 'tx_wscommerce_domain_model_pricerule', ['uid' => $series])->fetchOne()],
            'times_used: code 1, rule 1'
        );

        $this->initializeGuestSession();
        $cart = $this->get(CartService::class);
        $cart->add($this->productUid('DEMO-SHIRT-01'), 1);
        $this->assertSame(
            'used_up',
            $this->discountFields($codes[0], 'other@example.org')['couponError'],
            'same code again: used_up'
        );

        $this->assertSame(
            '',
            $this->discountFields($codes[2], 'other@example.org')['couponError'],
            'another code of the series: free'
        );

        $checkout = $this->buildCheckoutData('CH', true, ['coupon' => $codes[2], 'email' => 'race@example.org']);
        $this->resetPriceRuleCache();
        $settings = CheckoutSettings::fromSite($this->site());
        $language = $this->site()->getDefaultLanguage();
        $ctx = new PriceContext();
        $stale = $this->get(CheckoutCalculator::class)->calculate($checkout, $settings, $ctx, $language, false);

        $couponUid2 = (int)$this->couponRow($codes[2])['uid'];
        $usageConn->insert('tx_wscommerce_coupon_usage', [
            'rule' => $series,
            'coupon' => $couponUid2,
            'order_uid' => 999999,
            'coupon_code' => $codes[2],
            'email' => 'x@example.org',
        ]);

        $orderCountBefore = (int)$orderConn->count('uid', 'tx_wscommerce_order', []);
        $reason = null;
        try {
            $this->get(OrderService::class)->place($checkout, $stale, $settings, $this->site(), $language, 0);
        } catch (CartException $e) {
            $reason = $e->reason;
        }
        $this->assertSame('coupon_used_up', $reason, 'race on one code: refused');
        $this->assertSame($orderCountBefore, (int)$orderConn->count('uid', 'tx_wscommerce_order', []), 'race: nothing written');
        $usageConn->delete('tx_wscommerce_coupon_usage', ['order_uid' => 999999]);

        $this->resetPriceRuleCache();
        $stale = $this->get(CheckoutCalculator::class)->calculate($checkout, $settings, $ctx, $language, false);
        $couponConn->update('tx_wscommerce_domain_model_coupon', ['hidden' => 1], ['code' => $codes[2]]);
        $reason = null;
        try {
            $this->get(OrderService::class)->place($checkout, $stale, $settings, $this->site(), $language, 0);
        } catch (CartException $e) {
            $reason = $e->reason;
        }
        $this->assertSame('coupon_used_up', $reason, 'code disabled before placing: refused');
        $couponConn->update('tx_wscommerce_domain_model_coupon', ['hidden' => 0], ['code' => $codes[2]]);

        $ruleConn->update('tx_wscommerce_domain_model_pricerule', ['uses_total' => 1], ['uid' => $series]);
        $this->assertSame(
            'used_up',
            $this->discountFields($codes[3], 'other@example.org')['couponError'],
            'rule uses_total 1 reached by code 0 → code 3 used_up'
        );
        $ruleConn->update('tx_wscommerce_domain_model_pricerule', ['uses_total' => 0, 'uses_per_customer' => 1], ['uid' => $series]);

        $this->assertSame(
            'used_up',
            $this->discountFields($codes[3], 'test@example.org')['couponError'],
            'per customer over the series: same e-mail, other code → used_up'
        );
        $ruleConn->update('tx_wscommerce_domain_model_pricerule', ['uses_per_customer' => 0], ['uid' => $series]);

        $couponConn->update('tx_wscommerce_domain_model_coupon', ['uses_total' => 0], ['code' => $codes[0]]);
        $this->assertSame(
            '',
            $this->discountFields($codes[0], 'other@example.org')['couponError'],
            'code with uses 0 (unlimited): free again'
        );
        $couponConn->update('tx_wscommerce_domain_model_coupon', ['uses_total' => 1], ['code' => $codes[0]]);

        $this->get(OrderWorkflow::class)->change($orderUid, 'status', 'canceled', $GLOBALS['BE_USER'], '', false, '', 'new');
        $this->assertSame(
            [0, 0, ''],
            [
                (int)$this->couponRow($codes[0])['times_used'],
                (int)$ruleConn->select(['times_used'], 'tx_wscommerce_domain_model_pricerule', ['uid' => $series])->fetchOne(),
                $this->discountFields($codes[0], 'other@example.org')['couponError'],
            ],
            'cancel: code + rule times_used back to 0, code free'
        );
    }

    #[Test]
    public function dataHandlerGeneratesAndEnsuresCodeUniqueness(): void
    {
        $this->frontendRequest('kasse');
        $data = $this->createSeriesRuleAndCodes();
        $series = $data['series'];
        $plain = $data['plain'];
        $codes = $data['codes'];

        $couponConn = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_coupon');
        $ruleConn = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_pricerule');

        $dh = GeneralUtility::makeInstance(DataHandler::class);
        $dh->start([PriceRuleRepository::TABLE => [$series => ['generate_count' => 25, 'generate_length' => 6, 'generate_prefix' => 'dh', 'generate_uses' => 3]]], []);
        $dh->process_datamap();

        $dhCodes = $couponConn->select(['code', 'uses_total'], 'tx_wscommerce_domain_model_coupon', ['rule' => $series])->fetchAllAssociative();
        $validDh = count(array_filter($dhCodes, fn($r) => preg_match('/^DH[A-Z2-9]{6}$/', $r['code']) && (int)$r['uses_total'] === 3));
        $this->assertSame([225, 25], [count($dhCodes), $validDh], 'DataHandler save generated 25 more (DH + 6), uses 3');

        $this->assertSame(
            0,
            (int)$ruleConn->select(['generate_count'], 'tx_wscommerce_domain_model_pricerule', ['uid' => $series])->fetchOne(),
            'generate_count back to 0'
        );

        $dh = GeneralUtility::makeInstance(DataHandler::class);
        $dh->start([PriceRuleRepository::TABLE => [$series => ['title' => 'Serie 15 % (neu)']]], []);
        $dh->process_datamap();
        $this->assertSame(
            225,
            (int)$couponConn->count('uid', 'tx_wscommerce_domain_model_coupon', ['rule' => $series]),
            'saving again without count generates nothing'
        );

        $dh = GeneralUtility::makeInstance(DataHandler::class);
        $dh->start([PriceRuleRepository::TABLE => [$plain => ['coupon_code' => strtolower($codes[7])]]], []);
        $dh->process_datamap();
        $this->assertSame(
            'PLAIN5',
            $ruleConn->select(['coupon_code'], 'tx_wscommerce_domain_model_pricerule', ['uid' => $plain])->fetchOne(),
            'single code equal to a generated code is refused'
        );

        $dh = GeneralUtility::makeInstance(DataHandler::class);
        $dh->start(['tx_wscommerce_domain_model_coupon' => ['NEW1' => ['pid' => self::$demo['folder'], 'rule' => $series, 'code' => ' plain5 ']]], []);
        $dh->process_datamap();
        $this->assertFalse($this->couponRow('PLAIN5'), 'manual code equal to a rule code is refused');

        $dh = GeneralUtility::makeInstance(DataHandler::class);
        $dh->start(['tx_wscommerce_domain_model_coupon' => ['NEW2' => ['pid' => self::$demo['folder'], 'rule' => $series, 'code' => 'vip-anna']]], []);
        $dh->process_datamap();
        $this->assertTrue((bool)$this->couponRow('VIP-ANNA'), 'manual code stored upper case');

        // The script had one shirt in the cart from the previous section; we replicate that for the redeemable check.
        $this->initializeGuestSession();
        $this->get(CartService::class)->add($this->productUid('DEMO-SHIRT-01'), 1);

        $this->assertSame(
            '',
            $this->discountFields('vip-anna', 'other@example.org')['couponError'],
            'manual code redeemable'
        );
    }
}