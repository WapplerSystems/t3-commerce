<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Promotion;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use WapplerSystems\Commerce\Cart\CartService;
use WapplerSystems\Commerce\Cart\CartSession;
use WapplerSystems\Commerce\Checkout\CheckoutCalculator;
use WapplerSystems\Commerce\Checkout\CheckoutData;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Checkout\CheckoutSummary;
use WapplerSystems\Commerce\Order\OrderService;
use WapplerSystems\Commerce\Order\OrderWorkflow;
use WapplerSystems\Commerce\Pricing\Amount;
use WapplerSystems\Commerce\Pricing\PriceCalculator;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\Promotion\Condition\ConditionTree;
use WapplerSystems\Commerce\Promotion\PriceRuleRepository;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Cart rule condition trees and actions: normalization, cart/product conditions, found/subselect/attribute
 * conditions, discount action types (percent, fixed, fixed_item, buy_x_get_y), free shipping, customer history,
 * gift products, order placement and DataHandler integration.
 */
final class CartRuleConditionsTest extends CommerceTestCase
{
    private CartService $cart;
    private CartSession $session;
    private CheckoutCalculator $calculator;
    private CheckoutSettings $settings;
    private PriceCalculator $priceCalculator;
    private ProductRowRepository $productRows;
    private PriceRuleRepository $ruleRepository;
    /** @var array<string, int> title => uid */
    private array $shipping;
    /** @var array<string, int> title => uid */
    private array $payment;
    private int $ruleSorting = 0;

    /** @var list<int> rules created by the test */
    private array $createdRules = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser();
        $this->cart = $this->get(CartService::class);
        $this->session = $this->get(CartSession::class);
        $this->calculator = $this->get(CheckoutCalculator::class);
        $this->settings = CheckoutSettings::fromSite($this->site());
        $this->priceCalculator = $this->get(PriceCalculator::class);
        $this->productRows = new ProductRowRepository($this->getConnectionPool());
        $this->ruleRepository = $this->get(PriceRuleRepository::class);
        $methods = fn(string $table) => array_map('intval', array_column(
            $this->getConnectionPool()->getConnectionForTable($table)->select(['uid', 'title'], $table, ['pid' => self::$demo['folder']])->fetchAllAssociative(),
            'uid',
            'title'
        ));
        $this->shipping = $methods('tx_wscommerce_domain_model_shippingmethod');
        $this->payment = $methods('tx_wscommerce_domain_model_paymentmethod');
        $this->session->initialize($this->frontendRequest('kasse'));
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function group(array $conditions, string $aggregator = 'all', bool $value = true): array
    {
        return ['type' => 'group', 'aggregator' => $aggregator, 'value' => $value, 'conditions' => $conditions];
    }

    private function cartLeaf(string $attribute, string $operator, string $value): array
    {
        return ['type' => 'cart', 'attribute' => $attribute, 'operator' => $operator, 'value' => $value];
    }

    private function productLeaf(string $attribute, string $operator, string $value): array
    {
        return ['type' => 'product', 'attribute' => $attribute, 'operator' => $operator, 'value' => $value];
    }

    private function found(array $conditions, bool $value = true, string $aggregator = 'all'): array
    {
        return ['type' => 'found', 'value' => $value, 'aggregator' => $aggregator, 'conditions' => $conditions];
    }

    private function subselect(string $attribute, string $operator, string $value, array $conditions): array
    {
        return ['type' => 'subselect', 'attribute' => $attribute, 'operator' => $operator, 'value' => $value, 'aggregator' => 'all', 'conditions' => $conditions];
    }

    private function resetPriceRuleRepositoryCache(): void
    {
        (function () {
            $this->cache = [];
        })->call($this->ruleRepository);
    }

    private function createCartRule(array $row, array $categories = []): int
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_pricerule');
        $connection->insert(
            'tx_wscommerce_domain_model_pricerule',
            $row + [
                'pid' => self::$demo['folder'],
                'sorting' => ++$this->ruleSorting * 10,
                'tstamp' => time(),
                'crdate' => time(),
                'title' => $row['title'] ?? 'Test Rule',
                'rule_type' => $row['rule_type'] ?? 'cart',
                'action_type' => $row['action_type'] ?? 'percent',
                'discount' => $row['discount'] ?? '10',
            ]
        );
        $uid = (int)$connection->lastInsertId();
        $this->createdRules[] = $uid;
        $this->resetPriceRuleRepositoryCache();
        foreach ($categories as $categoryUid) {
            $this->getConnectionPool()->getConnectionForTable('sys_category_record_mm')->insert(
                'sys_category_record_mm',
                [
                    'uid_local' => $categoryUid,
                    'uid_foreign' => $uid,
                    'tablenames' => 'tx_wscommerce_domain_model_pricerule',
                    'fieldname' => 'categories',
                ]
            );
        }
        return $uid;
    }

    private function updateRule(int $uid, array $fields): void
    {
        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_pricerule')
            ->update('tx_wscommerce_domain_model_pricerule', $fields, ['uid' => $uid]);
        // the repository keeps the rules of a request
        $this->resetPriceRuleRepositoryCache();
    }

    /** Deletes the rules this test created (the demo rules stay), like a fresh start of the old script's $clear(). */
    private function clearRules(): void
    {
        foreach ($this->createdRules as $uid) {
            $this->deleteRule($uid);
        }
        $this->createdRules = [];
        $this->resetPriceRuleRepositoryCache();
    }

    private function deleteRule(int $uid): void
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_pricerule');
        $connection->delete('tx_wscommerce_domain_model_pricerule', ['uid' => $uid]);
        $this->getConnectionPool()->getConnectionForTable('sys_category_record_mm')->delete(
            'sys_category_record_mm',
            ['uid_foreign' => $uid, 'tablenames' => 'tx_wscommerce_domain_model_pricerule']
        );
        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_coupon_usage')->delete('tx_wscommerce_coupon_usage', ['rule' => $uid]);
    }

    private function getMethodUid(string $table, string $title): int
    {
        $methods = $table === 'tx_wscommerce_domain_model_shippingmethod' ? $this->shipping : $this->payment;
        return $methods[$title] ?? 0;
    }

    private function getCategoryUid(string $title): int
    {
        return (int)$this->getConnectionPool()->getConnectionForTable('sys_category')
            ->select(['uid'], 'sys_category', ['title' => $title])->fetchOne();
    }

    /** Option uids of an attribute by label, comma-separated as the condition editor stores them. */
    private function optionUids(string $attribute, array $labels): string
    {
        $qb = $this->getConnectionPool()->getQueryBuilderForTable(\WapplerSystems\Commerce\Attribute\AttributeDefinitionRepository::OPTION_TABLE);
        $uids = $qb->select('uid')->from(\WapplerSystems\Commerce\Attribute\AttributeDefinitionRepository::OPTION_TABLE)
            ->where(
                $qb->expr()->eq('attribute', (int)$attribute),
                $qb->expr()->in('label', $qb->createNamedParameter($labels, \Doctrine\DBAL\ArrayParameterType::STRING)),
            )
            ->executeQuery()->fetchFirstColumn();
        self::assertCount(count($labels), $uids, 'options ' . implode(', ', $labels));
        return implode(',', $uids);
    }

    private function getAttributeUid(string $code): int
    {
        return (int)$this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_attribute')
            ->select(['uid'], 'tx_wscommerce_domain_model_attribute', ['code' => $code])->fetchOne();
    }

    private function addToCart(array $items): void
    {
        $this->session->initialize($this->frontendRequest('kasse'));
        foreach ($items as [$sku, $quantity, $variantSku]) {
            $productUid = $this->productUid($sku);
            if ($variantSku !== null) {
                $this->cart->add($productUid, $quantity, $this->productUid($variantSku));
            } else {
                $this->cart->add($productUid, $quantity);
            }
        }
    }

    private function checkoutData(
        string $country = 'CH',
        string $shippingTitle = 'Paket Economy',
        string $paymentTitle = 'Rechnung',
        bool $sameAddress = true,
        array $extra = []
    ): CheckoutData {
        $shippingUid = $this->getMethodUid('tx_wscommerce_domain_model_shippingmethod', $shippingTitle);
        $paymentUid = $this->getMethodUid('tx_wscommerce_domain_model_paymentmethod', $paymentTitle);
        return CheckoutData::fromArray($extra + [
            'email' => $extra['email'] ?? 'test@example.org',
            'terms' => 1,
            'shipping_same' => $sameAddress ? 1 : 0,
            'shipping_method' => $shippingUid,
            'payment_method' => $paymentUid,
            'billing' => $extra['billing'] ?? [
                'first_name' => 'Max',
                'last_name' => 'Test',
                'street' => 'Weg 1',
                'zip' => '8000',
                'city' => 'Zürich',
                'country' => $country,
            ],
        ]);
    }

    private function calculateDiscount(
        string $country = 'CH',
        string $shippingTitle = 'Paket Economy',
        string $paymentTitle = 'Rechnung',
        array $extra = [],
        ?PriceContext $context = null
    ): CheckoutSummary {
        $this->resetPriceRuleRepositoryCache();
        $context = $context ?? new PriceContext();
        return $this->calculator->calculate(
            $this->checkoutData($country, $shippingTitle, $paymentTitle, true, $extra),
            $this->settings,
            $context,
            $this->site()->getDefaultLanguage(),
            false
        );
    }

    private function discountTotal(CheckoutSummary $summary): string
    {
        return $summary->discount->total->toDecimalString();
    }

    private function shippingCost(CheckoutSummary $summary, string $title): string
    {
        foreach ($summary->shippingMethods as $method) {
            if ($method['title'] === $title) {
                return $method['cost'] ?? 'n/a';
            }
        }
        return 'n/a';
    }

    private function taxSum(CheckoutSummary $summary): string
    {
        $sum = '0';
        foreach ($summary->lineTaxes as $line) {
            $sum = bcadd($sum, (string)$line['tax'], 2);
        }
        $sum = bcadd($sum, (string)$summary->shippingTax, 2);
        $sum = bcadd($sum, (string)$summary->paymentTax, 2);
        return $sum;
    }

    private function getLineBySku(CheckoutSummary $summary, string $sku): ?object
    {
        foreach ($summary->cart->lines as $line) {
            if ($line->sku === $sku) {
                return $line;
            }
        }
        return null;
    }

    private function setStock(string $sku, int $stock): void
    {
        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product')
            ->update('tx_wscommerce_domain_model_product', ['stock' => $stock], ['uid' => $this->productUid($sku)]);
    }

    private function getStock(string $sku): int
    {
        return (int)$this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product')
            ->select(['stock'], 'tx_wscommerce_domain_model_product', ['uid' => $this->productUid($sku)])->fetchOne();
    }

    // ---------------------------------------------------------------------
    // Tests
    // ---------------------------------------------------------------------

    #[Test]
    public function normalizationRemovesInvalidNodesAndLimitsDepth(): void
    {
        $normalized = ConditionTree::normalize(json_encode([
            'type' => 'group',
            'conditions' => [
                $this->cartLeaf('subtotal', '>=', '99,5'),
                $this->cartLeaf('evil', '==', 'x'),
                $this->productLeaf('sku', '==', 'A'),
                $this->found([
                    $this->cartLeaf('qty', '>', '1'),
                    $this->productLeaf('category', 'in', ' 3, ,4,3'),
                ]),
                $this->subselect('qty', '>=', 'abc', []),
                $this->cartLeaf('qty', 'contains', '1'),
            ],
        ]), ConditionTree::MODE_CART);

        self::assertSame([
            'type' => 'group',
            'aggregator' => 'all',
            'value' => true,
            'conditions' => [
                $this->cartLeaf('subtotal', '>=', '99.5'),
                $this->found([
                    $this->productLeaf('category', 'in', '3,4'),
                ]),
            ],
        ], $normalized, 'normalize: unknown/misplaced/invalid dropped, number comma → dot, list cleaned');

        self::assertSame([null, null, null], [
            ConditionTree::normalize('', 'cart'),
            ConditionTree::normalize('{x', 'cart'),
            ConditionTree::normalize(json_encode($this->group([])), 'cart'),
        ], 'normalize: empty / garbage → null');

        self::assertNull(
            ConditionTree::normalize($this->group([$this->cartLeaf('qty', '>', '1')]), 'actions'),
            'normalize actions: cart leaves not allowed'
        );

        $deep = $this->group([$this->cartLeaf('qty', '>', '1')]);
        for ($i = 0; $i < 12; $i++) {
            $deep = $this->group([$deep]);
        }
        self::assertNull(ConditionTree::normalize(json_encode($deep), 'cart'), 'normalize: depth limit drops the too deep part');
    }

    #[Test]
    public function cartConditionSubtotalThreshold(): void
    {
        $this->createCartRule(['conditions' => $this->group([$this->cartLeaf('subtotal', '>=', '100')])]);

        $this->addToCart([['DEMO-SHIRT-01', 2, null]]);
        self::assertSame('0.00', $this->discountTotal($this->calculateDiscount()), 'subtotal >= 100: 98 → nothing');

        $this->addToCart([['DEMO-SHIRT-01', 3, null]]);
        self::assertSame('14.70', $this->discountTotal($this->calculateDiscount()), 'subtotal >= 100: 147 → 14.70');
    }

    #[Test]
    public function cartConditionAnyCountryOrQuantity(): void
    {
        $this->createCartRule(['conditions' => $this->group([
            $this->cartLeaf('country', 'in', 'DE,AT'),
            $this->cartLeaf('qty', '>=', '5'),
        ], 'any')]);

        $this->addToCart([['DEMO-SHIRT-01', 2, null]]);
        self::assertSame(['0.00', '9.80'], [
            $this->discountTotal($this->calculateDiscount()),
            $this->discountTotal($this->calculateDiscount('DE', 'Paket international', 'Vorkasse')),
        ], 'any(country DE/AT, qty >= 5): CH, 2 pcs → nothing; DE → 9.80');

        $this->addToCart([['DEMO-SHIRT-01', 5, null]]);
        self::assertSame('24.50', $this->discountTotal($this->calculateDiscount()), '… CH, 5 pcs → 24.50');
    }

    #[Test]
    public function cartConditionShippingAndPaymentMethod(): void
    {
        $expressUid = $this->getMethodUid('tx_wscommerce_domain_model_shippingmethod', 'Paket Express');
        $invoiceUid = $this->getMethodUid('tx_wscommerce_domain_model_paymentmethod', 'Rechnung');
        $otherPaymentTitle = array_values(array_diff(array_keys($this->payment), ['Rechnung']))[0];

        $this->createCartRule(['conditions' => $this->group([
            $this->cartLeaf('shipping_method', 'in', (string)$expressUid),
            $this->cartLeaf('payment_method', '!in', (string)$invoiceUid),
        ])]);

        $this->addToCart([['DEMO-SHIRT-01', 2, null]]);
        self::assertSame(['0.00', '0.00', '9.80'], [
            $this->discountTotal($this->calculateDiscount()),
            $this->discountTotal($this->calculateDiscount('CH', 'Paket Express')),
            $this->discountTotal($this->calculateDiscount('CH', 'Paket Express', $otherPaymentTitle)),
        ], "Express and not invoice: economy/invoice 0, express/invoice 0, express/$otherPaymentTitle 9.80");
    }

    #[Test]
    public function cartConditionWeightAndZip(): void
    {
        $this->createCartRule(['conditions' => $this->group([
            $this->cartLeaf('weight', '>', '0.5'),
            $this->cartLeaf('zip', 'starts', '80'),
        ])]);

        $this->addToCart([['DEMO-SHIRT-01', 2, null]]);
        self::assertSame('0.00', $this->discountTotal($this->calculateDiscount()), 'weight > 0.5 kg: 0.30 → nothing');

        $this->addToCart([['DEMO-SHIRT-01', 2, null], ['DEMO-BOHNEN', 1, 'DEMO-BOHNEN-500']]);
        self::assertSame('12.59', $this->discountTotal($this->calculateDiscount()), 'weight 0.80, zip 8000 starts 80 → 10 % of 125.90 = 12.59');

        $this->addToCart([['DEMO-SHIRT-01', 2, null], ['DEMO-BOHNEN', 1, 'DEMO-BOHNEN-500']]);
        self::assertSame('0.00', $this->discountTotal($this->calculateDiscount('CH', 'Paket Economy', 'Rechnung', [
            'billing' => ['first_name' => 'A', 'last_name' => 'B', 'street' => 'W 1', 'zip' => '3000', 'city' => 'Bern', 'country' => 'CH'],
        ])), 'zip 3000 → nothing');
    }

    #[Test]
    public function foundConditionOnCategories(): void
    {
        $kaffee = (string)$this->getCategoryUid('Kaffee');
        $kurse = (string)$this->getCategoryUid('Kurse');
        $ruleUid = $this->createCartRule(['conditions' => $this->group([
            $this->found([$this->productLeaf('category', 'in', $kaffee)]),
        ])]);

        $this->addToCart([['DEMO-SHIRT-01', 1, null]]);
        self::assertSame('0.00', $this->discountTotal($this->calculateDiscount()), 'found Kaffee: shirt only → nothing');

        $this->addToCart([['DEMO-SHIRT-01', 1, null], ['DEMO-BOHNEN', 1, 'DEMO-BOHNEN-250']]);
        self::assertSame('6.39', $this->discountTotal($this->calculateDiscount()), 'found Kaffee via variant parent category → 10 % of 63.90 = 6.39');

        // Negated found (all false = no course)
        $this->clearRules();
        $ruleUid = $this->createCartRule(['conditions' => $this->group([
            $this->found([$this->productLeaf('category', 'in', $kurse)], true, 'all'),
        ], 'all', false)]);

        $this->addToCart([['DEMO-SHIRT-01', 1, null]]);
        self::assertSame('4.90', $this->discountTotal($this->calculateDiscount()), 'all false (no course in cart): shirt → 4.90');

        $this->addToCart([['DEMO-SHIRT-01', 1, null], ['DEMO-SERVICE', 1, null]]);
        self::assertSame('0.00', $this->discountTotal($this->calculateDiscount()), '… with a course → nothing');

        // found=false
        $this->clearRules();
        $ruleUid = $this->createCartRule(['conditions' => $this->group([
            $this->found([$this->productLeaf('category', 'in', $kurse)], false),
        ])]);
        self::assertSame('0.00', $this->discountTotal($this->calculateDiscount()), 'found=false (not found) with a course → nothing');
    }

    #[Test]
    public function subselectConditionsOnQuantityAndRowTotal(): void
    {
        $zubehoer = (string)$this->getCategoryUid('Zubehör');
        $ruleUid = $this->createCartRule(['conditions' => $this->group([
            $this->subselect('qty', '>=', '3', [$this->productLeaf('category', 'in', $zubehoer)]),
        ])]);

        $this->addToCart([['DEMO-TASSE-01', 2, null], ['DEMO-SHIRT-01', 5, null]]);
        self::assertSame('0.00', $this->discountTotal($this->calculateDiscount()), 'subselect qty of Zubehör >= 3: 2 cups (+5 shirts) → nothing');

        $this->addToCart([['DEMO-TASSE-01', 2, null], ['DEMO-FILTER-04', 1, null]]);
        self::assertSame('3.22', $this->discountTotal($this->calculateDiscount()), '2 cups + 1 filter → 10 % of 32.20 = 3.22');

        $this->clearRules();
        $ruleUid = $this->createCartRule(['conditions' => $this->group([
            $this->subselect('row_total', '>', '50', [$this->productLeaf('sku', 'starts', 'demo-tasse')]),
        ])]);

        $this->addToCart([['DEMO-TASSE-01', 3, null]]);
        self::assertSame('0.00', $this->discountTotal($this->calculateDiscount()), 'subselect row total of cups > 50: 43.50 → nothing');

        $this->addToCart([['DEMO-TASSE-01', 4, null]]);
        self::assertSame('5.80', $this->discountTotal($this->calculateDiscount()), '58.00 → 5.80');
    }

    #[Test]
    public function productAttributeConditions(): void
    {
        $spuelmaschinenfest = (string)$this->getAttributeUid('spuelmaschinenfest');
        $gewicht = (string)$this->getAttributeUid('gewicht_g');
        $material = (string)$this->getAttributeUid('material');
        $inhalt = (string)$this->getAttributeUid('inhalt_ml');
        $farbe = (string)$this->getAttributeUid('farbe');

        $this->addToCart([['DEMO-TASSE-01', 1, null]]);
        $cases = [
            ['boolean spuelmaschinenfest == 1 (cup)', $this->productLeaf('attr:' . $spuelmaschinenfest, '==', '1'), '1.45'],
            ['boolean == 0 (cup is 1)', $this->productLeaf('attr:' . $spuelmaschinenfest, '==', '0'), '0.00'],
            ['number gewicht_g >= 150', $this->productLeaf('attr:' . $gewicht, '>=', '150'), '1.45'],
            ['number gewicht_g < 150', $this->productLeaf('attr:' . $gewicht, '<', '150'), '0.00'],
            ['text material contains porzellan', $this->productLeaf('attr:' . $material, 'contains', 'porzellan'), '1.45'],
            ['text material != Porzellan', $this->productLeaf('attr:' . $material, '!=', 'Porzellan'), '0.00'],
            ['decimal inhalt_ml == 80', $this->productLeaf('attr:' . $inhalt, '==', '80'), '1.45'],
            ['no value (farbe) in → not met', $this->productLeaf('attr:' . $farbe, 'in', $this->optionUids($farbe, ['Rot'])), '0.00'],
            ['no value (farbe) !in → met', $this->productLeaf('attr:' . $farbe, '!in', $this->optionUids($farbe, ['Rot'])), '1.45'],
        ];
        foreach ($cases as [$label, $leaf, $expected]) {
            $this->clearRules();
            $ruleUid = $this->createCartRule(['conditions' => $this->group([$this->found([$leaf])])]);
            self::assertSame($expected, $this->discountTotal($this->calculateDiscount()), 'attribute: ' . $label);
        }

        // Option farbe on jacket variants
        $this->addToCart([['DEMO-JACKE', 1, 'DEMO-JACKE-ROT-S']]);
        $this->clearRules();
        $ruleUid = $this->createCartRule(['conditions' => $this->group([
            $this->found([$this->productLeaf('attr:' . $farbe, 'in', $this->optionUids($farbe, ['Rot', 'Blau']))]),
        ])]);
        self::assertSame('18.90', $this->discountTotal($this->calculateDiscount()), 'option farbe in Rot/Blau: red jacket → 18.90');

        $this->addToCart([['DEMO-JACKE', 1, 'DEMO-JACKE-SCHWARZ-M']]);
        self::assertSame('0.00', $this->discountTotal($this->calculateDiscount()), '… black jacket → nothing');
    }

    #[Test]
    public function discountAmountAndCapActions(): void
    {
        $zubehoer = (string)$this->getCategoryUid('Zubehör');
        $ruleUid = $this->createCartRule(['action_type' => 'fixed_item', 'discount' => '2', 'discount_qty' => 3]);

        $this->addToCart([['DEMO-FILTER-04', 5, null]]);
        self::assertSame('6.00', $this->discountTotal($this->calculateDiscount()), '2.00 per piece, max. 3 pieces: 6.00');

        $this->clearRules();
        $ruleUid = $this->createCartRule(['action_type' => 'fixed_item', 'discount' => '5', 'discount_qty' => 0]);
        $this->addToCart([['DEMO-FILTER-04', 2, null]]);
        self::assertSame('6.40', $this->discountTotal($this->calculateDiscount()), '5.00 per piece on a 3.20 item: capped at the line 6.40');

        $this->clearRules();
        $ruleUid = $this->createCartRule(['action_type' => 'percent', 'discount' => '50', 'discount_step' => 2]);
        $this->addToCart([['DEMO-TASSE-01', 3, null]]);
        self::assertSame('14.50', $this->discountTotal($this->calculateDiscount()), '50 % in steps of 2: 3 cups → 2 count → 14.50');

        $this->clearRules();
        $ruleUid = $this->createCartRule(['action_type' => 'buy_x_get_y', 'discount' => '1', 'discount_step' => 2, 'discount_qty' => 0]);
        $this->addToCart([['DEMO-FILTER-04', 7, null]]);
        self::assertSame('6.40', $this->discountTotal($this->calculateDiscount()), 'buy 2 get 1: 7 filters → 2 free = 6.40');

        $this->addToCart([['DEMO-FILTER-04', 2, null]]);
        self::assertSame('0.00', $this->discountTotal($this->calculateDiscount()), 'buy 2 get 1: 2 filters → nothing');

        $this->updateRule($ruleUid, ['discount_qty' => 1]);
        $this->addToCart([['DEMO-FILTER-04', 7, null]]);
        self::assertSame('3.20', $this->discountTotal($this->calculateDiscount()), '… max. 1 piece → 3.20');

        $this->clearRules();
        $ruleUid = $this->createCartRule([
            'action_type' => 'buy_x_get_y',
            'discount' => '1',
            'discount_step' => 2,
            'discount_qty' => 0,
            'actions' => $this->group([$this->productLeaf('sku', '==', 'DEMO-TASSE-01')]),
        ]);
        $this->addToCart([['DEMO-FILTER-04', 3, null], ['DEMO-TASSE-01', 3, null]]);
        self::assertSame('14.50', $this->discountTotal($this->calculateDiscount()), 'buy 2 get 1 only on cups → 14.50');

        // Max discount spread by weight
        $this->clearRules();
        $ruleUid = $this->createCartRule([
            'action_type' => 'percent',
            'discount' => '10',
            'max_discount' => '3',
            'actions' => $this->group([$this->productLeaf('category', 'in', $zubehoer)]),
        ]);
        $this->addToCart([['DEMO-TASSE-01', 2, null], ['DEMO-FILTER-04', 10, null]]);
        $summary = $this->calculateDiscount();
        $lineOf = function (CheckoutSummary $s, string $sku): ?object {
            foreach ($s->cart->lines as $line) {
                if ($line->sku === $sku) {
                    return $line;
                }
            }
            return null;
        };
        $cupsLine = $lineOf($summary, 'DEMO-TASSE-01');
        $filterLine = $lineOf($summary, 'DEMO-FILTER-04');
        self::assertSame(
            ['3.00', $summary->discount->lineDiscounts[$cupsLine->uid]->toDecimalString(), $summary->discount->lineDiscounts[$filterLine->uid]->toDecimalString()],
            [$this->discountTotal($summary), '1.43', '1.57'],
            'max discount 3 spread by weight (29 : 32) → 1.43 + 1.57'
        );
        self::assertSame($summary->taxTotal, $this->taxSum($summary), 'tax still adds up');
    }

    #[Test]
    public function freeShippingForMatchingItems(): void
    {
        $kaffee = (string)$this->getCategoryUid('Kaffee');

        $this->addToCart([['DEMO-SHIRT-01', 1, null], ['DEMO-BOHNEN', 3, 'DEMO-BOHNEN-1000']]);
        $summary = $this->calculateDiscount('DE', 'Paket international', 'Vorkasse');
        self::assertSame('29.00', $this->shippingCost($summary, 'Paket international'), 'no rule: DE 3.15 kg international 29');

        $this->createCartRule([
            'discount' => '0',
            'free_shipping' => 2,
            'actions' => $this->group([$this->productLeaf('category', 'in', $kaffee)]),
        ]);
        $summary = $this->calculateDiscount('DE', 'Paket international', 'Vorkasse');
        self::assertSame(
            ['19.00', '0.00', false, 1],
            [
                $this->shippingCost($summary, 'Paket international'),
                $this->discountTotal($summary),
                $summary->discount->freeShipping,
                count($summary->discount->freeShippingLines),
            ],
            'free shipping for coffee only: charged 0.15 kg → 19, discount 0, lines = coffee'
        );

        $this->addToCart([['DEMO-BOHNEN', 3, 'DEMO-BOHNEN-1000']]);
        $summary = $this->calculateDiscount('DE', 'Paket international', 'Vorkasse');
        self::assertSame('0.00', $this->shippingCost($summary, 'Paket international'), 'only coffee in the cart → shipping 0');

        $this->addToCart([['DEMO-SHIRT-01', 1, null]]);
        $summary = $this->calculateDiscount('DE', 'Paket international', 'Vorkasse');
        self::assertSame(
            ['19.00', []],
            [$this->shippingCost($summary, 'Paket international'), $summary->discount->freeShippingLines],
            'no coffee → rule does not apply, normal shipping'
        );

        // a new rule: free shipping for the whole shipment (free_shipping=1), no item conditions
        $this->clearRules();
        $this->createCartRule(['discount' => '0', 'free_shipping' => 1]);
        $this->addToCart([['DEMO-SHIRT-01', 1, null], ['DEMO-BOHNEN', 3, 'DEMO-BOHNEN-1000']]);
        $summary = $this->calculateDiscount('DE', 'Paket international', 'Vorkasse');
        self::assertSame('0.00', $this->shippingCost($summary, 'Paket international'), 'whole shipment free (1) still works');
    }

    #[Test]
    public function discountAlsoOnShipping(): void
    {
        $this->createCartRule(['discount' => '50', 'apply_to_shipping' => 1]);

        $this->addToCart([['DEMO-SHIRT-01', 1, null]]);
        $summary = $this->calculateDiscount();
        self::assertSame(
            ['24.50', '4.50', '9.50'],
            [$this->discountTotal($summary), $this->shippingCost($summary, 'Paket Economy'), $this->shippingCost($summary, 'Paket Express')],
            '50 % also on shipping: items 24.50, Economy 9 → 4.50, Express 19 → 9.50'
        );
        self::assertSame('29.00', (string)$summary->grandTotal, 'grand total 49 − 24.50 + 4.50 = 29.00');
        self::assertSame($summary->taxTotal, $this->taxSum($summary), 'tax adds up with reduced shipping');

        // a new rule: fixed amount, also on shipping
        $this->clearRules();
        $ruleUid = $this->createCartRule(['action_type' => 'fixed', 'discount' => '52', 'apply_to_shipping' => 1]);
        $summary = $this->calculateDiscount();
        self::assertSame(
            ['49.00', '6.00'],
            [$this->discountTotal($summary), $this->shippingCost($summary, 'Paket Economy')],
            'fixed 52 on 49: items 49, rest 3 off shipping → 6.00'
        );

        $this->updateRule($ruleUid, ['discount' => '80']);
        $summary = $this->calculateDiscount();
        self::assertSame('0.00', $this->shippingCost($summary, 'Paket Economy'), 'fixed 80: shipping not below 0');

        $this->updateRule($ruleUid, ['discount' => '80', 'max_discount' => '50']);
        $summary = $this->calculateDiscount();
        self::assertSame('8.00', $this->shippingCost($summary, 'Paket Economy'), 'fixed 80, max 50: 49 items + 1 shipping → 8.00');

        // a new rule: coupon, 50 % also on shipping, only for coffee (not in the cart)
        $this->clearRules();
        $this->createCartRule([
            'discount' => '50',
            'apply_to_shipping' => 1,
            'coupon_code' => 'HALFSHIP',
            'actions' => $this->group([$this->productLeaf('category', 'in', (string)$this->getCategoryUid('Kaffee'))]),
        ]);
        $summary = $this->calculateDiscount('CH', 'Paket Economy', 'Rechnung', ['coupon' => 'halfship']);
        self::assertSame(
            ['', 'HALFSHIP', '4.50', '0.00'],
            [$summary->discount->couponError, $summary->discount->couponCode, $this->shippingCost($summary, 'Paket Economy'), $this->discountTotal($summary)],
            'no matching item, only shipping: coupon counts as redeemed, shipping 4.50, items 0'
        );

        // a new rule: amount per piece, "also on shipping" set – shipping stays untouched
        $this->clearRules();
        $this->createCartRule(['action_type' => 'fixed_item', 'discount' => '1', 'apply_to_shipping' => 1]);
        self::assertNotSame('0.00', $this->discountTotal($this->calculateDiscount()), 'the rule applies to the items');
        $summary = $this->calculateDiscount();
        self::assertSame('9.00', $this->shippingCost($summary, 'Paket Economy'), 'amount per piece does not touch shipping');
    }

    #[Test]
    public function customerHistoryConditions(): void
    {
        $tag = bin2hex(random_bytes(3));
        $orderConnection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order');
        $insertOrder = function (string $email, string $status, string $total, string $refunded = '0', string $siteId = 'main', int $feUser = 0) use ($orderConnection, $tag): void {
            $orderConnection->insert('tx_wscommerce_order', [
                'order_number' => 'HIST-' . $tag . '-' . bin2hex(random_bytes(2)),
                'email' => $email,
                'status' => $status,
                'grand_total' => $total,
                'refunded_total' => $refunded,
                'site' => $siteId,
                'fe_user' => $feUser,
                'crdate' => time(),
            ]);
        };
        $regular = "stamm-$tag@example.org";
        $insertOrder($regular, 'shipped', '120.00');
        $insertOrder($regular, 'new', '80.00', '30.00');
        $insertOrder($regular, 'canceled', '500.00');
        $insertOrder($regular, 'new', '999.00', '0', 'other-site');
        $insertOrder("ACCOUNT-$tag@example.org", 'new', '10.00', '0', 'main', 999999);

        // First order condition
        $this->createCartRule(['conditions' => $this->group([$this->cartLeaf('customer_orders', '==', '0')])]);
        $this->addToCart([['DEMO-SHIRT-01', 1, null]]);
        self::assertSame('4.90', $this->discountTotal($this->calculateDiscount('CH', 'Paket Economy', 'Rechnung', ['email' => "neu-$tag@example.org"])), 'first order: new e-mail → 4.90');
        self::assertSame('0.00', $this->discountTotal($this->calculateDiscount('CH', 'Paket Economy', 'Rechnung', ['email' => strtoupper($regular)])), 'first order: regular customer (2 orders on this site, canceled + other site ignored) → nothing');

        // With store context
        $siteContext = new PriceContext([], '1', null, 'main');
        $calculateInStore = function (string $email) use ($siteContext): string {
            $this->resetPriceRuleRepositoryCache();
            return $this->calculator->calculate(
                $this->checkoutData('CH', 'Paket Economy', 'Rechnung', true, ['email' => $email]),
                $this->settings,
                $siteContext,
                $this->site()->getDefaultLanguage(),
                false
            )->discount->total->toDecimalString();
        };
        $ruleUid = $this->getLastRuleUid();
        $this->updateRule($ruleUid, ['conditions' => $this->group([
            $this->cartLeaf('customer_orders', '==', '2'),
            $this->cartLeaf('customer_revenue', '>=', '170'),
        ])]);
        self::assertSame('4.90', $calculateInStore($regular), 'regular in store main: 2 orders, revenue 120 + 80 − 30 = 170 → 4.90');

        $this->updateRule($ruleUid, ['conditions' => $this->group([$this->cartLeaf('customer_revenue', '>', '170')])]);
        self::assertSame('0.00', $calculateInStore($regular), 'revenue > 170 → nothing');
        self::assertSame('4.90', $this->discountTotal($this->calculateDiscount('CH', 'Paket Economy', 'Rechnung', ['email' => $regular])), 'without store all stores count (999 more) → 4.90');

        // Logged-in user via account uid
        $this->updateRule($ruleUid, ['conditions' => $this->group([$this->cartLeaf('customer_orders', '>=', '1')])]);
        $this->resetPriceRuleRepositoryCache();
        $lines = $this->cart->build(new PriceContext(), $this->site()->getDefaultLanguage(), false);
        $cartRules = (function () {
            return $this->cartRules;
        })->call($this->calculator);
        $applyForUser = function (int $feUser, string $email) use ($cartRules, $lines): string {
            return $cartRules->apply(
                $lines->lines,
                new Amount($lines->subtotal),
                '',
                $this->settings->storagePids,
                [],
                $feUser,
                $email,
                'main'
            )->total->toDecimalString();
        };
        self::assertSame(['4.90', '0.00'], [
            $applyForUser(999999, 'x@example.org'),
            $applyForUser(888888, ''),
        ], 'logged-in: order under the account counts (other e-mail), unknown account + no e-mail → nothing');
    }

    #[Test]
    public function giftProductIsAddedAndStockManaged(): void
    {
        $cupUid = $this->productUid('DEMO-TASSE-01');
        $jacketParentUid = $this->productUid('DEMO-JACKE');
        $jacketVariantUid = $this->productUid('DEMO-JACKE-ROT-M');
        $ruleUid = $this->createCartRule([
            'title' => 'Tasse gratis ab 50',
            'discount' => '0',
            'gift_product' => $cupUid,
            'gift_qty' => 2,
            'conditions' => $this->group([$this->cartLeaf('subtotal', '>=', '50')]),
        ]);

        $this->addToCart([['DEMO-SHIRT-01', 1, null]]);
        $summary = $this->calculateDiscount();
        self::assertSame(0, count(array_filter($summary->cart->lines, fn($l) => $l->gift)), 'subtotal 49: no gift');

        $this->addToCart([['DEMO-SHIRT-01', 2, null]]);
        $summary = $this->calculateDiscount();
        $giftLines = array_values(array_filter($summary->cart->lines, fn($l) => $l->gift));
        self::assertSame(1, count($giftLines), 'subtotal 98: gift line present');
        $gift = $giftLines[0];
        self::assertSame(
            [2, '0.00', '14.50', 'Tasse gratis ab 50', true],
            [$gift->quantity, $gift->rowTotal, $gift->regularUnitPrice, $gift->giftRule, ($gift->uid ?? 0) < 0],
            'gift line 2 × cup at 0, regular 14.50, rule title'
        );
        self::assertSame(
            ['98.00', '107.00', '0.6600'],
            [$summary->goodsTotal, (string)$summary->grandTotal, $summary->weight],
            'goods 98, grand 98 + 9 shipping, weight incl. cups (0.30 + 0.36)'
        );
        self::assertSame($summary->taxTotal, $this->taxSum($summary), 'tax unchanged by the gift');

        // Stock restrictions
        $stockBefore = $this->getStock('DEMO-TASSE-01');
        $this->setStock('DEMO-TASSE-01', 3);
        $this->addToCart([['DEMO-SHIRT-01', 2, null], ['DEMO-TASSE-01', 2, null]]);
        $giftLines = array_values(array_filter($this->calculateDiscount()->cart->lines, fn($l) => $l->gift));
        self::assertSame(1, $giftLines[0]->quantity ?? 0, 'stock 3, 2 cups bought → only 1 free');

        $this->addToCart([['DEMO-SHIRT-01', 2, null], ['DEMO-TASSE-01', 3, null]]);
        self::assertSame(0, count(array_filter($this->calculateDiscount()->cart->lines, fn($l) => $l->gift)), 'stock used up by the cart → no gift');
        $this->setStock('DEMO-TASSE-01', $stockBefore);

        // Configurable parent as gift is excluded
        $this->updateRule($ruleUid, ['gift_product' => $jacketParentUid]);
        $this->addToCart([['DEMO-SHIRT-01', 2, null]]);
        self::assertSame(0, count(array_filter($this->calculateDiscount()->cart->lines, fn($l) => $l->gift)), 'configurable product as gift → left out');

        // Variant as gift via coupon
        $this->updateRule($ruleUid, ['gift_product' => $jacketVariantUid, 'gift_qty' => 1, 'coupon_code' => 'JACKE']);
        $this->addToCart([['DEMO-SHIRT-01', 2, null]]);
        $summary = $this->calculateDiscount('CH', 'Paket Economy', 'Rechnung', ['coupon' => 'jacke']);
        $giftLines = array_values(array_filter($summary->cart->lines, fn($l) => $l->gift));
        $gift = $giftLines[0];
        self::assertSame(
            ['', 'JACKE', 'Barista-Jacke Canvas', 2],
            [$summary->discount->couponError, $summary->discount->couponCode, $gift->title ?? '', count($gift->variant ?? [])],
            'variant as gift via coupon: code redeemed, jacket line with variant axes'
        );

        // Place order with gift
        $this->updateRule($ruleUid, ['gift_product' => $cupUid, 'gift_qty' => 1, 'coupon_code' => '']);
        $stockBefore = $this->getStock('DEMO-TASSE-01');
        $data = $this->checkoutData('CH', 'Paket Economy', 'Rechnung');
        $this->resetPriceRuleRepositoryCache();
        $summary = $this->calculator->calculate($data, $this->settings, new PriceContext(), $this->site()->getDefaultLanguage(), false);
        $order = $this->get(OrderService::class)->place($data, $summary, $this->settings, $this->site(), $this->site()->getDefaultLanguage(), 0)['order'];
        $items = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order_item')
            ->select(['sku', 'quantity', 'unit_price', 'gift', 'details'], 'tx_wscommerce_order_item', ['order_uid' => $order['uid']], [], ['sorting' => 'ASC'])
            ->fetchAllAssociative();
        $giftItems = array_values(array_filter($items, fn($i) => (int)$i['gift'] === 1));
        self::assertSame(1, count($giftItems), 'order item: gift present');
        self::assertSame(
            ['DEMO-TASSE-01', '0.0000', 'Gratisartikel: Tasse gratis ab 50'],
            [$giftItems[0]['sku'] ?? '', (string)($giftItems[0]['unit_price'] ?? ''), $giftItems[0]['details'] ?? ''],
            'order item: gift flag, price 0, detail line'
        );
        self::assertSame($stockBefore - 1, $this->getStock('DEMO-TASSE-01'), 'gift stock booked');

        // Cancel restores stock
        $this->get(OrderWorkflow::class)->change((int)$order['uid'], 'status', 'canceled', $GLOBALS['BE_USER'], '', false, '', 'new');
        self::assertSame($stockBefore, $this->getStock('DEMO-TASSE-01'), 'cancel gives the gift stock back');
    }

    #[Test]
    public function orderPlacementStoresDiscountAndFreeShipping(): void
    {
        $kaffee = (string)$this->getCategoryUid('Kaffee');
        $this->createCartRule([
            'discount' => '10',
            'free_shipping' => 2,
            'actions' => $this->group([$this->productLeaf('category', 'in', $kaffee)]),
        ]);

        $this->addToCart([['DEMO-SHIRT-01', 1, null], ['DEMO-BOHNEN', 3, 'DEMO-BOHNEN-1000']]);
        $data = $this->checkoutData('DE', 'Paket international', 'Vorkasse');
        $this->resetPriceRuleRepositoryCache();
        $summary = $this->calculator->calculate($data, $this->settings, new PriceContext(), $this->site()->getDefaultLanguage(), false);
        $order = $this->get(OrderService::class)->place($data, $summary, $this->settings, $this->site(), $this->site()->getDefaultLanguage(), 0)['order'];

        self::assertSame(
            ['14.97', '19.00'],
            [$order['discount_total'], (string)$order['shipping_total']],
            'order: discount 14.97 (10 % coffee), shipping 19'
        );

        // Restore stock
        $this->get(OrderWorkflow::class)->change((int)$order['uid'], 'status', 'canceled', $GLOBALS['BE_USER'], '', false, '', 'new');
    }

    #[Test]
    public function dataHandlerNormalizesConditionTrees(): void
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([
            'tx_wscommerce_domain_model_pricerule' => [
                'NEW1' => [
                    'pid' => self::$demo['folder'],
                    'title' => 'DH',
                    'rule_type' => 'cart',
                    'action_type' => 'buy_x_get_y',
                    'discount' => '1',
                    'discount_step' => 2,
                    'free_shipping' => 2,
                    'conditions' => json_encode(['type' => 'group', 'conditions' => [
                        $this->cartLeaf('subtotal', '>=', '10,5'),
                        ['type' => 'bogus'],
                    ]]),
                    'actions' => json_encode($this->group([$this->productLeaf('sku', '==', 'X')])),
                ],
            ],
        ], []);
        $dataHandler->process_datamap();
        $uid = (int)($dataHandler->substNEWwithIDs['NEW1'] ?? 0);
        self::assertGreaterThan(0, $uid, 'DataHandler rule created');

        $row = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_pricerule')
            ->select(['action_type', 'free_shipping', 'conditions', 'actions'], 'tx_wscommerce_domain_model_pricerule', ['uid' => $uid])
            ->fetchAssociative();
        self::assertSame(
            ['buy_x_get_y', 2],
            [$row['action_type'] ?? null, (int)($row['free_shipping'] ?? -1)],
            'DataHandler: buy_x_get_y + free shipping 2 accepted'
        );
        // assertEquals: MySQL stores JSON columns with sorted keys (MariaDB as sent) – the order of keys is no content
        self::assertEquals(
            ['type' => 'group', 'aggregator' => 'all', 'value' => true, 'conditions' => [
                $this->cartLeaf('subtotal', '>=', '10.5'),
            ]],
            json_decode((string)$row['conditions'], true),
            'DataHandler: conditions normalized'
        );

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start(['tx_wscommerce_domain_model_pricerule' => [$uid => ['conditions' => '']]], []);
        $dataHandler->process_datamap();
        $storedConditions = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_pricerule')
            ->select(['conditions'], 'tx_wscommerce_domain_model_pricerule', ['uid' => $uid])
            ->fetchOne();
        self::assertSame('[]', (string)$storedConditions, 'DataHandler: emptied tree stored as [] (no conditions)');
    }

    /** The rule this test created last (the demo folder holds demo rules too). */
    private function getLastRuleUid(): int
    {
        return (int)end($this->createdRules);
    }
}