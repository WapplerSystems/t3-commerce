<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Refund;

use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Database\ConnectionPool;
use WapplerSystems\Commerce\Order\OrderWorkflow;
use WapplerSystems\Commerce\Payment\OnlineRefundService;
use WapplerSystems\Commerce\Payment\PaymentProviderRegistry;
use WapplerSystems\Commerce\Payment\PaymentTransactionRepository;
use WapplerSystems\Commerce\Payment\Provider\TestProvider;
use WapplerSystems\Commerce\Refund\CreditMemoRepository;
use WapplerSystems\Commerce\Refund\CreditMemoService;
use WapplerSystems\Commerce\Refund\Exception\RefundException;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Online refunds of credit memos using the test payment provider.
 *
 * Covers partial online/offline/pending refunds, unavailable or failing providers,
 * cancellation with automatic online refund and the “refunded by hand” workflow.
 * Each test places a real order (and adds the payment fee the demo catalog cannot produce)
 * before exercising CreditMemoService and OnlineRefundService.
 */
final class RefundTest extends CommerceTestCase
{
    private ConnectionPool $pool;
    private CreditMemoService $service;
    private CreditMemoRepository $memos;
    private OrderWorkflow $workflow;
    private PaymentTransactionRepository $transactions;
    private OnlineRefundService $online;

    protected function setUp(): void
    {
        parent::setUp();
        // the simulated payment provider (refunds without money); an instance setting under EXTENSIONS would be
        // dropped at boot because the extension has no ext_conf_template.txt
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['ws_commerce']['testPaymentProvider'] = true;
        $this->pool = $this->getConnectionPool();
        $this->service = $this->get(CreditMemoService::class);
        $this->memos = $this->get(CreditMemoRepository::class);
        $this->workflow = $this->get(OrderWorkflow::class);
        $this->transactions = new PaymentTransactionRepository($this->pool);
        $this->online = new OnlineRefundService(
            new PaymentProviderRegistry([new TestProvider($this->transactions)]),
            $this->transactions,
            new NullLogger()
        );
    }

    #[Test]
    public function partialOnlineThenOfflineThenRestOnline(): void
    {
        $uid = $this->createFixtureOrder(['DEMO-TASSE-01' => 3, 'DEMO-FILTER-04' => 1]);
        $order = $this->order($uid);
        $items = $this->itemUids($uid);
        $aUid = $items['DEMO-TASSE-01'];
        $bUid = $items['DEMO-FILTER-04'];
        $aPrice = (float)$this->row('tx_wscommerce_order_item', ['uid' => $aUid])['unit_price'];
        $bPrice = (float)$this->row('tx_wscommerce_order_item', ['uid' => $bUid])['unit_price'];
        $shippingPartial = '4.50';
        $fee = '2.00';
        $grandTotal = $order['grand_total'];

        $opt = $this->online->options($order);
        self::assertSame(
            ['test', bcadd((string)$grandTotal, '0', 2)],
            [$opt['provider'] ?? null, $opt['max'] ?? null],
            'options: test provider, max = the order total'
        );

        $m1 = $this->service->create($uid, [$aUid => 1], $shippingPartial, false, '', 0, 0, '0', true);
        self::assertSame(
            [$this->formatAmount($aPrice + (float)$shippingPartial), 'refunded', true],
            [$m1['grand_total'], $m1['refund_status'], str_starts_with($m1['refund_reference'], 'test_refund_')],
            'memo 1 online: refunded, reference'
        );

        $rows = $this->refundRows($uid);
        $sale = $this->transactions->findPaidSale($uid);
        self::assertSame(
            [1, 'refunded', $this->formatTransactionAmount($aPrice + (float)$shippingPartial), true, true],
            [
                count($rows),
                $rows[0]['status'],
                $rows[0]['amount'],
                (int)$rows[0]['parent_transaction'] === (int)$sale['uid'],
                $rows[0]['reference'] === $m1['refund_reference'],
            ],
            'refund transaction: type refund, parent = sale, amount'
        );
        self::assertSame('sale', $this->transactions->findLatestForOrder($uid)['transaction_type'], 'latest payment attempt is still the sale');

        $m2 = $this->service->create($uid, [$aUid => 1], '0', false, '', 0);
        self::assertSame(
            ['', 1],
            [$m2['refund_status'], count($this->refundRows($uid))],
            'memo 2 offline: no refund row, status empty'
        );
        self::assertSame(
            $this->subtractAmount($grandTotal, $this->formatAmount($aPrice + (float)$shippingPartial)),
            $this->online->options($this->order($uid))['max'],
            'online max = paid − online refunds'
        );

        $m3 = $this->service->create($uid, [$aUid => 1, $bUid => 1], $shippingPartial, false, '', 0, 0, $fee, true);
        self::assertSame(
            ['refunded', 'refunded', 2],
            [$m3['refund_status'], $this->order($uid)['payment_status'], count($this->refundRows($uid))],
            'memo 3 online, order fully refunded'
        );
    }

    #[Test]
    public function providerRefusesNothingWritten(): void
    {
        $uid = $this->createFixtureOrder(
            ['DEMO-TASSE-01' => 3, 'DEMO-FILTER-04' => 1],
            'paid',
            'test',
            'kunde+refundfail@mailtest.wappler.systems'
        );
        $items = $this->itemUids($uid);
        $aUid = $items['DEMO-TASSE-01'];
        $numbersBefore = $this->countMemos();
        $stockAfterOrder = $this->stock('DEMO-TASSE-01');

        self::assertSame(
            'online_failed',
            $this->reason(fn() => $this->service->create($uid, [$aUid => 1], '0', true, '', 0, 0, '0', true)),
            'refused → online_failed'
        );
        self::assertSame(
            [0, 0, '0.0000'],
            [
                $this->countMemos() - $numbersBefore,
                count($this->refundRows($uid)),
                $this->order($uid)['refunded_total'],
            ],
            'refused: no memo, no refund row, nothing refunded, stock unchanged'
        );
        self::assertSame($stockAfterOrder, $this->stock('DEMO-TASSE-01'), 'refused: stock unchanged');

        $m = $this->service->create($uid, [$aUid => 1], '0', false, '', 0);
        self::assertSame('', $m['refund_status'], 'same order offline still possible');
    }

    #[Test]
    public function pendingRefundCountsAgainstMax(): void
    {
        $uid = $this->createFixtureOrder(
            ['DEMO-TASSE-01' => 3, 'DEMO-FILTER-04' => 1],
            'paid',
            'test',
            'kunde+refundpending@mailtest.wappler.systems'
        );
        $items = $this->itemUids($uid);
        $bUid = $items['DEMO-FILTER-04'];
        $bPrice = (float)$this->row('tx_wscommerce_order_item', ['uid' => $bUid])['unit_price'];
        $grandTotal = $this->order($uid)['grand_total'];

        $m = $this->service->create($uid, [$bUid => 1], '0', false, '', 0, 0, '0', true);
        $rows = $this->refundRows($uid);

        self::assertSame(
            ['pending', 'pending', $this->subtractAmount($grandTotal, $this->formatAmount($bPrice))],
            [$m['refund_status'], $rows[0]['status'], $this->online->options($this->order($uid))['max']],
            'pending refund: memo pending, row pending, counts against max'
        );
    }

    #[Test]
    public function notRefundableOnline(): void
    {
        $uid = $this->createFixtureOrder(
            ['DEMO-TASSE-01' => 1],
            'paid',
            'prepayment',
            'kunde@mailtest.wappler.systems',
            false,
            'Vorkasse'
        );
        $items = $this->itemUids($uid);
        $aUid = $items['DEMO-TASSE-01'];

        self::assertNull($this->online->options($this->order($uid)), 'prepayment: no online options');
        self::assertSame(
            'online_unavailable',
            $this->reason(fn() => $this->service->create($uid, [$aUid => 1], '0', false, '', 0, 0, '0', true)),
            'prepayment: online requested → online_unavailable'
        );

        $uid2 = $this->createFixtureOrder(
            ['DEMO-TASSE-01' => 1],
            'paid',
            'test',
            'kunde@mailtest.wappler.systems',
            false,
            'Online-Zahlung (Test)'
        );
        self::assertNull($this->online->options($this->order($uid2)), 'test provider without paid sale: no options');
    }

    #[Test]
    public function cancellationRefundsOnlineAndFailures(): void
    {
        $uid = $this->createFixtureOrder(['DEMO-TASSE-01' => 3, 'DEMO-FILTER-04' => 1]);
        $items = $this->itemUids($uid);
        $aUid = $items['DEMO-TASSE-01'];

        $this->service->create($uid, [$aUid => 1], '0', false, '', 0, 0, '0', true);
        $this->workflow->changeBySystem($uid, 'status', 'canceled', 'test');
        $mm = $this->memos->findForOrder($uid);
        $sale = $this->transactions->findPaidSale($uid);

        self::assertSame(
            [2, 'refunded', 'refunded', bcadd((string)$this->order($uid)['grand_total'], '0', 2)],
            [count($mm), end($mm)['refund_status'], $this->order($uid)['payment_status'], $this->transactions->refundedAmount((int)$sale['uid'])],
            'cancel: remainder memo online, all refunded online'
        );

        $uid2 = $this->createFixtureOrder(
            ['DEMO-TASSE-01' => 3, 'DEMO-FILTER-04' => 1],
            'paid',
            'test',
            'kunde+refundfail@mailtest.wappler.systems'
        );
        $this->workflow->changeBySystem($uid2, 'status', 'canceled', 'test');
        self::assertSame(
            [0, 'paid', '0.0000'],
            [count($this->memos->findForOrder($uid2)), $this->order($uid2)['payment_status'], $this->order($uid2)['refunded_total']],
            'cancel, provider refuses: no memo, still paid, remainder refundable'
        );
    }

    #[Test]
    public function paymentStatusRefundedByHandCreatesOfflineMemo(): void
    {
        $uid = $this->createFixtureOrder(['DEMO-TASSE-01' => 3, 'DEMO-FILTER-04' => 1]);
        $this->workflow->changeBySystem($uid, 'payment_status', 'refunded', 'test');
        $memos = $this->memos->findForOrder($uid);

        self::assertSame(
            ['', 0],
            [$memos[0]['refund_status'], count($this->refundRows($uid))],
            'refunded by hand: offline memo, no refund row'
        );
    }

    private function createFixtureOrder(
        array $items,
        string $paymentStatus = 'paid',
        string $provider = 'test',
        string $email = 'kunde@mailtest.wappler.systems',
        bool $withSale = true,
        string $paymentMethod = 'Online-Zahlung (Test)'
    ): int {
        $order = $this->placeOrder($items, 'CH', 'Paket Economy', $paymentMethod);
        $uid = (int)$order['uid'];
        $this->addPaymentFee($uid);

        $connection = $this->pool->getConnectionForTable('tx_wscommerce_order');
        $connection->update(
            'tx_wscommerce_order',
            [
                'payment_status' => $paymentStatus,
                'paid_at' => $paymentStatus === 'paid' ? time() : 0,
                'payment_provider' => $provider,
                'email' => $email,
            ],
            ['uid' => $uid]
        );

        if ($withSale && $paymentStatus === 'paid') {
            $order = $this->order($uid);
            $this->pool->getConnectionForTable('tx_wscommerce_payment_transaction')->insert(
                'tx_wscommerce_payment_transaction',
                [
                    'crdate' => time(),
                    'order_uid' => $uid,
                    'provider' => $provider,
                    'transaction_type' => 'sale',
                    'status' => $paymentStatus,
                    'amount' => $order['grand_total'],
                    'currency' => $order['currency'],
                    'reference' => 'test_' . bin2hex(random_bytes(6)),
                ]
            );
        }

        return $uid;
    }

    /** The demo catalog has no payment fee, so add the script’s 2.00 fee to the placed order. */
    private function addPaymentFee(int $uid): void
    {
        $order = $this->order($uid);
        $connection = $this->pool->getConnectionForTable('tx_wscommerce_order');
        $connection->update(
            'tx_wscommerce_order',
            [
                'payment_fee' => '2.00',
                'payment_fee_tax' => '0.15',
                'payment_fee_tax_rate' => '8.1',
                'tax_total' => $this->addAmount($order['tax_total'], '0.15'),
                'grand_total' => $this->addAmount($order['grand_total'], '2.00'),
            ],
            ['uid' => $uid]
        );
    }

    private function order(int $uid): array
    {
        return $this->row('tx_wscommerce_order', ['uid' => $uid]);
    }

    /** @return array<string, int> SKU => order item uid */
    private function itemUids(int $orderUid): array
    {
        $qb = $this->pool->getQueryBuilderForTable('tx_wscommerce_order_item');
        $qb->select('uid', 'sku')->from('tx_wscommerce_order_item');
        $qb->where($qb->expr()->eq('order_uid', $qb->createNamedParameter($orderUid)));
        return array_column($qb->executeQuery()->fetchAllAssociative(), 'uid', 'sku');
    }

    private function refundRows(int $orderUid): array
    {
        $qb = $this->pool->getQueryBuilderForTable('tx_wscommerce_payment_transaction');
        $qb->select('*')->from('tx_wscommerce_payment_transaction');
        $qb->where($qb->expr()->eq('order_uid', $qb->createNamedParameter($orderUid)));
        $qb->andWhere($qb->expr()->eq('transaction_type', $qb->createNamedParameter('refund')));
        $qb->orderBy('uid', 'ASC');
        return $qb->executeQuery()->fetchAllAssociative();
    }

    private function stock(string $sku): int
    {
        return (int)$this->row('tx_wscommerce_domain_model_product', ['uid' => $this->productUid($sku)])['stock'];
    }

    private function reason(callable $fn): ?string
    {
        try {
            $fn();
            return null;
        } catch (RefundException $e) {
            return $e->reason;
        }
    }

    private function countMemos(): int
    {
        return $this->pool->getConnectionForTable('tx_wscommerce_creditmemo')->count('*', 'tx_wscommerce_creditmemo', []);
    }

    private function formatAmount(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }

    private function formatTransactionAmount(float $amount): string
    {
        return number_format($amount, 4, '.', '');
    }

    private function addAmount(string $left, string $right): string
    {
        return bcadd($left, $right, 2);
    }

    private function subtractAmount(string $left, string $right): string
    {
        return bcsub($left, $right, 2);
    }
}