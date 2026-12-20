<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Payment;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Context\Context;
use WapplerSystems\Commerce\Payment\OnlineRefundService;
use WapplerSystems\Commerce\Payment\PaymentService;
use WapplerSystems\Commerce\Payment\Provider\TestProvider;
use WapplerSystems\Commerce\Payment\RefundNoticeHandler;
use WapplerSystems\Commerce\Refund\CreditMemoService;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Refund webhooks through PaymentService with the simulated provider: the result of a pending refund of the shop
 * (completed / failed), a refund made in the provider's account (partial, full), a chargeback, and a refund of the
 * shop reported before its credit memo is stored (deliver again; after the retry window taken as unknown).
 */
final class RefundWebhookTest extends CommerceTestCase
{
    private const URL = 'https://shop/_commerce/payment/webhook/test';

    private PaymentService $payments;
    private TestProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();
        // the simulated payment provider; an instance setting under EXTENSIONS would be dropped at boot
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['ws_commerce']['testPaymentProvider'] = true;
        $this->payments = $this->get(PaymentService::class);
        $this->provider = $this->get(TestProvider::class);
    }

    /** @return array{uid: int, sale: array<string, mixed>} a paid order of the test provider with its sale */
    private function paidOrder(string $email = 'kunde@mailtest.wappler.systems'): array
    {
        $order = $this->placeOrder(['DEMO-TASSE-01' => 2], 'CH', 'Paket Economy', 'Online-Zahlung (Test)');
        $uid = (int)$order['uid'];
        $pool = $this->getConnectionPool();
        $pool->getConnectionForTable('tx_wscommerce_order')->update('tx_wscommerce_order', ['payment_status' => 'paid', 'paid_at' => time(), 'payment_provider' => 'test', 'email' => $email], ['uid' => $uid]);
        // the order placed with the test provider has its (open) sale: paid now
        $pool->getConnectionForTable('tx_wscommerce_payment_transaction')->update('tx_wscommerce_payment_transaction', ['status' => 'paid'], ['order_uid' => $uid, 'transaction_type' => 'sale']);
        return ['uid' => $uid, 'sale' => $this->row('tx_wscommerce_payment_transaction', ['order_uid' => $uid, 'transaction_type' => 'sale'])];
    }

    private function hook(array $sale, string $status, array $refund): int
    {
        return $this->payments->handleWebhook('test', $this->provider->refundWebhookRequest(self::URL, (string)$sale['reference'], $status, $refund + ['currency' => (string)$sale['currency']]));
    }

    /** @return list<array<string, mixed>> */
    private function refunds(int $order): array
    {
        return $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_payment_transaction')
            ->select(['*'], 'tx_wscommerce_payment_transaction', ['order_uid' => $order, 'transaction_type' => 'refund'], [], ['uid' => 'ASC'])->fetchAllAssociative();
    }

    /** @return list<string> comments of the history notes, oldest first */
    private function notes(int $order): array
    {
        return array_column($this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order_history')
            ->select(['comment'], 'tx_wscommerce_order_history', ['order_uid' => $order, 'field' => 'note'], [], ['uid' => 'ASC'])->fetchAllAssociative(), 'comment');
    }

    private function itemUid(int $order): int
    {
        return (int)$this->row('tx_wscommerce_order_item', ['order_uid' => $order])['uid'];
    }

    #[Test]
    public function pendingRefundOfTheShopGetsItsResult(): void
    {
        ['uid' => $uid, 'sale' => $sale] = $this->paidOrder('kunde+refundpending@mailtest.wappler.systems');
        $memo = $this->get(CreditMemoService::class)->create($uid, [$this->itemUid($uid) => 1], '0', false, '', 0, 0, '0', true);
        self::assertSame('pending', $memo['refund_status']);

        $refund = ['reference' => $memo['refund_reference'], 'amount' => $memo['grand_total'], 'requestId' => 'wsc-refund-x', 'createdAt' => time()];
        self::assertSame(200, $this->hook($sale, 'refunded', $refund));
        self::assertSame(
            ['refunded', 'refunded', 1],
            [$this->refunds($uid)[0]['status'], $this->row('tx_wscommerce_creditmemo', ['uid' => $memo['uid']])['refund_status'], count($this->notes($uid))],
            'pending refund completed: row and credit memo refunded, one note'
        );
        self::assertStringContainsString('completed', $this->notes($uid)[0]);

        self::assertSame(200, $this->hook($sale, 'failed', $refund), 'a later contrary delivery');
        self::assertSame(['refunded', 1], [$this->refunds($uid)[0]['status'], count($this->notes($uid))], 'a final refund stays final');
    }

    #[Test]
    public function pendingRefundOfTheShopFails(): void
    {
        ['uid' => $uid, 'sale' => $sale] = $this->paidOrder('kunde+refundpending@mailtest.wappler.systems');
        $memo = $this->get(CreditMemoService::class)->create($uid, [$this->itemUid($uid) => 1], '0', false, '', 0, 0, '0', true);
        $order = $this->row('tx_wscommerce_order', ['uid' => $uid]);
        $online = $this->get(OnlineRefundService::class);
        $maxWhilePending = $online->options($order)['max'];

        self::assertSame(200, $this->hook($sale, 'failed', ['reference' => $memo['refund_reference'], 'amount' => $memo['grand_total'], 'requestId' => 'wsc-refund-x', 'createdAt' => time()]));
        self::assertSame(
            ['failed', 'failed', bcadd($maxWhilePending, $memo['grand_total'], 2)],
            [$this->refunds($uid)[0]['status'], $this->row('tx_wscommerce_creditmemo', ['uid' => $memo['uid']])['refund_status'], $online->options($order)['max']],
            'failed: row and memo failed, the amount can be refunded online again'
        );
        self::assertStringContainsString('FAILED', $this->notes($uid)[0]);
    }

    #[Test]
    public function refundsInTheProviderAccountAreRecorded(): void
    {
        ['uid' => $uid, 'sale' => $sale] = $this->paidOrder();
        $total = bcadd((string)$sale['amount'], '0', 2);

        self::assertSame(200, $this->hook($sale, 'refunded', ['reference' => 'ext_1', 'amount' => '5.00']));
        $order = $this->row('tx_wscommerce_order', ['uid' => $uid]);
        self::assertSame(
            ['paid', 1, bcsub($total, '5.00', 2)],
            [$order['payment_status'], count($this->refunds($uid)), $this->get(OnlineRefundService::class)->options($order)['max']],
            'partial refund outside the shop: recorded, still paid, counts against later online refunds'
        );
        self::assertStringContainsString('no credit memo', $this->notes($uid)[0]);
        self::assertStringNotContainsString('LLL:', $this->notes($uid)[0], 'the provider by name, not its label reference');

        self::assertSame(200, $this->hook($sale, 'refunded', ['reference' => 'ext_2', 'amount' => bcsub($total, '5.00', 2)]));
        self::assertSame(['refunded', 2], [$this->row('tx_wscommerce_order', ['uid' => $uid])['payment_status'], count($this->refunds($uid))], 'the rest refunded → payment status refunded');
    }

    #[Test]
    public function chargebackIsNoted(): void
    {
        ['uid' => $uid, 'sale' => $sale] = $this->paidOrder();
        self::assertSame(200, $this->hook($sale, 'refunded', ['reference' => 'rev_1', 'amount' => (string)$sale['amount'], 'reversal' => true]));
        self::assertSame(['refunded', 'reversal'], [$this->row('tx_wscommerce_order', ['uid' => $uid])['payment_status'], $this->refunds($uid)[0]['error_message']]);
        self::assertStringContainsString('chargeback', $this->notes($uid)[0]);
    }

    #[Test]
    public function refundOfTheShopReportedBeforeItsCreditMemoIsDeliveredAgain(): void
    {
        ['uid' => $uid, 'sale' => $sale] = $this->paidOrder();
        $early = ['reference' => 'test_refund_early', 'amount' => '5.00', 'requestId' => 'wsc-refund-' . $uid . '-GS-9-5.00', 'createdAt' => time()];
        self::assertSame(503, $this->hook($sale, 'refunded', $early), 'shop refund without its row yet → deliver again');
        self::assertSame([[], 0], [$this->refunds($uid), (int)$this->getConnectionPool()->getConnectionForTable('tx_wscommerce_payment_event')->count('*', 'tx_wscommerce_payment_event', [])], 'nothing written, the event is forgotten');

        // PaymentService counts with the request time of the context, which may lag behind time()
        $now = (int)$this->get(Context::class)->getPropertyFromAspect('date', 'timestamp');
        $late = ['createdAt' => $now - RefundNoticeHandler::RETRY_WINDOW - 1] + $early;
        self::assertSame(200, $this->hook($sale, 'refunded', $late), 'after the retry window: taken as a refund the shop does not know');
        self::assertSame(1, count($this->refunds($uid)));
        self::assertStringContainsString('no credit memo has it', $this->notes($uid)[0]);
    }
}
