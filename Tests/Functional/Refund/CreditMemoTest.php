<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Refund;

use PHPUnit\Framework\Attributes\Test;
use WapplerSystems\Commerce\Invoice\InvoiceRenderer;
use WapplerSystems\Commerce\Invoice\ZugferdPdfGenerator;
use WapplerSystems\Commerce\Numbering\NumberRange;
use WapplerSystems\Commerce\Numbering\NumberRangeService;
use WapplerSystems\Commerce\Order\OrderWorkflow;
use WapplerSystems\Commerce\Refund\CreditMemoRepository;
use WapplerSystems\Commerce\Refund\CreditMemoService;
use WapplerSystems\Commerce\Refund\Exception\RefundException;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Credit memos: number ranges, partial and full refunds with restocking, automatic memos on cancellation
 * and payment status changes, invoice rendering for memos and unique memo numbers.
 */
final class CreditMemoTest extends CommerceTestCase
{
    private array $orderTemplate = [];

    protected function siteSettings(): array
    {
        return [
            'creditmemo' => [
                'prefix' => 'GS-',
                'length' => 6,
                'start' => 1,
                'step' => 1,
                'period' => 'infinite',
            ],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser();
        $this->orderTemplate = $this->createOrderTemplate();
    }

    /**
     * Creates a realistic order row for use as template. The order is placed via the real checkout and then
     * removed again, because the credit memo tests need completely custom monetary values that cannot be
     * produced by the demo catalog.
     */
    private function createOrderTemplate(): array
    {
        $order = $this->placeOrder(['DEMO-TASSE-01' => 1]);
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order');
        $uid = (int)$order['uid'];
        $connection->delete('tx_wscommerce_order_item', ['order_uid' => $uid]);
        $connection->delete('tx_wscommerce_order_history', ['order_uid' => $uid]);
        $connection->delete('tx_wscommerce_order', ['uid' => $uid]);

        // Restore the stock consumed by the template order.
        $productUid = $this->productUid('DEMO-TASSE-01');
        $stock = (int)$connection->select(['stock'], 'tx_wscommerce_domain_model_product', ['uid' => $productUid])->fetchOne();
        $connection->update('tx_wscommerce_domain_model_product', ['stock' => $stock + 1], ['uid' => $productUid]);

        unset($order['uid']);
        return $order;
    }

    private function freshOrder(string $paymentStatus = 'paid'): int
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order');
        $row = $this->orderTemplate;
        $number = 'CMTEST-' . bin2hex(random_bytes(3));
        $connection->insert('tx_wscommerce_order', array_merge($row, [
            'pid' => self::$demo['folder'],
            'order_number' => $number,
            'invoice_number' => '',
            'status' => 'processing',
            'payment_status' => $paymentStatus,
            'payment_provider' => 'prepayment',
            'paid_at' => $paymentStatus === 'paid' ? time() : 0,
            'canceled_at' => 0,
            'shipped_at' => 0,
            'completed_at' => 0,
            'access_token_hash' => hash('sha256', $number),
            'currency' => 'EUR',
            'prices_include_tax' => 1,
            'subtotal' => '40.00',
            'discount_total' => '3.00',
            'shipping_total' => '7.00',
            'shipping_tax' => '0.52',
            'shipping_tax_rate' => '8.1',
            'payment_fee' => '2.00',
            'payment_fee_tax' => '0.15',
            'payment_fee_tax_rate' => '8.1',
            'tax_total' => '2.94',
            'grand_total' => '46.00',
            'refunded_total' => '0',
            'tax_breakdown' => json_encode([['rate' => '2.6', 'amount' => '0.25'], ['rate' => '8.1', 'amount' => '2.69']]),
            'site' => 'main',
            'fe_user' => 0,
        ]));
        $uid = (int)$connection->lastInsertId();

        $product = $this->productUid('DEMO-TASSE-01');
        $base = ['order_uid' => $uid, 'parent_product' => 0, 'product_type' => 'simple', 'details' => '', 'options' => '', 'downloadable_links' => ''];
        $connection->insert('tx_wscommerce_order_item', $base + ['product' => $product, 'sku' => 'A', 'title' => 'Tasse', 'quantity' => 3, 'unit_price' => '10.00', 'row_total' => '30.00', 'discount_amount' => '3.00', 'tax_rate' => '8.1', 'tax_amount' => '2.02']);
        $connection->insert('tx_wscommerce_order_item', $base + ['product' => 0, 'product_type' => 'virtual', 'sku' => 'B', 'title' => 'Buch', 'quantity' => 1, 'unit_price' => '10.00', 'row_total' => '10.00', 'discount_amount' => '0', 'tax_rate' => '2.6', 'tax_amount' => '0.25']);

        return $uid;
    }

    private function itemUid(int $orderUid, string $sku): int
    {
        return (int)$this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order_item')
            ->select(['uid'], 'tx_wscommerce_order_item', ['order_uid' => $orderUid, 'sku' => $sku])->fetchOne();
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

    #[Test]
    public function numberRangesWork(): void
    {
        $range = new NumberRange('creditmemo', 'test', 'GS-{Y}-', '-X', 100, 5, 4, 'yearly');
        $ts = mktime(12, 0, 0, 3, 15, 2027);
        self::assertSame('creditmemo:test:2027', $range->sequenceName($ts), 'range: name per year');
        self::assertSame('GS-2027-0105-X', $range->format(105, $ts), 'range: format');

        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_sequence');
        $numbers = $this->get(NumberRangeService::class);

        $connection->delete('tx_wscommerce_sequence', ['name' => 'creditmemo:test:2027']);
        self::assertSame('GS-2027-0100-X', $numbers->next($connection, $range, $ts), 'range: first = start');
        self::assertSame('GS-2027-0105-X', $numbers->next($connection, $range, $ts), 'range: step');
        $connection->delete('tx_wscommerce_sequence', ['name' => 'creditmemo:test:2027']);

        self::assertSame('GS-', NumberRange::fromSite($this->site(), 'creditmemo')->prefix, 'range: site default creditmemo prefix');
    }

    #[Test]
    public function partialRefundFlowAndInvoices(): void
    {
        $service = $this->get(CreditMemoService::class);
        $memos = $this->get(CreditMemoRepository::class);
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order');

        $uid = $this->freshOrder();
        $iA = $this->itemUid($uid, 'A');
        $iB = $this->itemUid($uid, 'B');

        self::assertSame('empty', $this->reason(fn() => $service->create($uid, [], '0', false, '', 0)), 'nothing chosen');
        self::assertSame('too_many', $this->reason(fn() => $service->create($uid, [$iA => 4], '0', false, '', 0)), 'too many');
        self::assertSame('unknown_item', $this->reason(fn() => $service->create($uid, [999999 => 1], '0', false, '', 0)), 'foreign item');
        self::assertSame('shipping_too_high', $this->reason(fn() => $service->create($uid, [], '7.01', false, '', 0)), 'shipping too high');
        self::assertSame('negative', $this->reason(fn() => $service->create($uid, [], '-1', false, '', 0)), 'negative');

        $stockBefore = $this->stock('DEMO-TASSE-01');
        $m1 = $service->create($uid, [$iA => 1], '3,50', true, 'Bruch', 0);
        self::assertSame(['9.00', '3.50', '0.26', '0.93', '12.50'], [$m1['subtotal'], $m1['shipping_refund'], $m1['shipping_tax'], $m1['tax_total'], $m1['grand_total']], 'memo 1: lines 1/3 of (30-3)=9.00, tax 0.67, shipping 3.50 tax 0.26');
        self::assertSame(true, (bool)preg_match('/^GS-\d{6}$/', $m1['number']), 'memo 1: number from range');
        self::assertSame($stockBefore + 1, $this->stock('DEMO-TASSE-01'), 'memo 1: restocked');

        $order = $connection->select(['*'], 'tx_wscommerce_order', ['uid' => $uid])->fetchAssociative();
        self::assertSame(['12.5000', 'paid'], [$order['refunded_total'], $order['payment_status']], 'order refunded_total, still paid');

        $m2 = $service->create($uid, [$iA => 1], '0', false, '', 0);
        self::assertSame(['9.00', '0.67'], [$m2['subtotal'], $m2['tax_total']], 'memo 2: 9.00 / tax 0.67');

        $r = $service->refundable($order);
        self::assertSame([1, 1, '3.50', '2.00'], [$r['items'][$iA]['quantity'], $r['items'][$iB]['quantity'], $r['shipping'], $r['fee']], 'refundable after 2 memos');

        self::assertSame('fee_too_high', $this->reason(fn() => $service->create($uid, [], '0', false, '', 0, 0, '2.01')), 'fee too high');

        $m3 = $service->create($uid, [$iA => 1, $iB => 1], '3.50', false, '', 0, 0, '2.00');
        self::assertSame(['19.00', '0.26', '0.15', '1.34', '24.50'], [$m3['subtotal'], $m3['shipping_tax'], $m3['payment_fee_tax'], $m3['tax_total'], $m3['grand_total']], 'memo 3: remainder A 9.00 tax 0.68, B 10.00 tax 0.25, ship 3.50 tax 0.26, fee 2.00 tax 0.15');

        $sum = bcadd(bcadd($m1['grand_total'], $m2['grand_total'], 2), $m3['grand_total'], 2);
        self::assertSame('46.00', $sum, 'sum of memos = grand total');
        $taxSum = bcadd(bcadd($m1['tax_total'], $m2['tax_total'], 2), $m3['tax_total'], 2);
        self::assertSame('2.94', $taxSum, 'sum of memo taxes = order tax + shipping + fee tax');

        $order = $connection->select(['*'], 'tx_wscommerce_order', ['uid' => $uid])->fetchAssociative();
        self::assertSame(['46.0000', 'refunded'], [$order['refunded_total'], $order['payment_status']], 'fully refunded → payment refunded');
        self::assertSame('already_refunded', $this->reason(fn() => $service->create($uid, [], '1', false, '', 0)), 'no more memo');
        self::assertSame([1, 2, 3], array_column($memos->findForOrder($uid), 'sequence'), '3 memos, sequence');
        self::assertSame([['rate' => '2.6', 'amount' => '0.25'], ['rate' => '8.1', 'amount' => '1.09']], json_decode($m3['tax_breakdown'], true), 'tax breakdown memo 3');

        // e-invoice of memo 3
        $xml = $this->get(ZugferdPdfGenerator::class)->xrechnung($order, $this->site(), $m3);
        self::assertSame(true, str_contains($xml, '<ram:TypeCode>381</ram:TypeCode>'), 'xml: type 381');
        self::assertSame(true, str_contains($xml, '<ram:ID>' . $m3['number'] . '</ram:ID>'), 'xml: memo number');
        self::assertSame(true, str_contains($xml, '<ram:IssuerAssignedID>' . $order['order_number'] . '</ram:IssuerAssignedID>'), 'xml: references invoice');
        self::assertSame(true, str_contains($xml, '<ram:GrandTotalAmount>24.50</ram:GrandTotalAmount>'), 'xml: grand total 24.50');

        $pdf = $this->get(ZugferdPdfGenerator::class)->pdf($order, $this->site(), $m1);
        self::assertSame(true, str_starts_with($pdf, '%PDF'), 'pdf: starts %PDF');

        $html = $this->get(InvoiceRenderer::class)->render($order, $this->site(), null, false, '', $m1);
        self::assertSame([true, true], [str_contains($html, $m1['number']), str_contains($html, '9,00') || str_contains($html, '9.00')], 'html: memo number + 9,00');
    }

    #[Test]
    public function cancelPaidOrderRestocksAndCreatesRemainderMemo(): void
    {
        $service = $this->get(CreditMemoService::class);
        $memos = $this->get(CreditMemoRepository::class);
        $workflow = $this->get(OrderWorkflow::class);
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order');

        $uid = $this->freshOrder();
        $iA = $this->itemUid($uid, 'A');
        $s0 = $this->stock('DEMO-TASSE-01');
        $service->create($uid, [$iA => 1], '0', true, '', 0);
        self::assertSame($s0 + 1, $this->stock('DEMO-TASSE-01'), 'cancel test: restocked 1');

        $workflow->changeBySystem($uid, 'status', 'canceled', 'test');
        self::assertSame($s0 + 3, $this->stock('DEMO-TASSE-01'), 'cancel: rest restocked (2 more, not 3)');

        $order = $connection->select(['*'], 'tx_wscommerce_order', ['uid' => $uid])->fetchAssociative();
        self::assertSame([2, '46.0000', 'refunded'], [count($memos->findForOrder($uid)), $order['refunded_total'], $order['payment_status']], 'cancel: remainder memo, all refunded');
    }

    #[Test]
    public function refundViaPaymentStatusCreatesFullMemo(): void
    {
        $memos = $this->get(CreditMemoRepository::class);
        $workflow = $this->get(OrderWorkflow::class);
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order');

        $uid = $this->freshOrder();
        $workflow->changeBySystem($uid, 'payment_status', 'refunded', 'test');
        $order = $connection->select(['*'], 'tx_wscommerce_order', ['uid' => $uid])->fetchAssociative();
        self::assertSame([1, '46.0000'], [count($memos->findForOrder($uid)), $order['refunded_total']], 'payment refunded → one full memo');
    }

    #[Test]
    public function creditMemoNumbersAreUnique(): void
    {
        $service = $this->get(CreditMemoService::class);
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_creditmemo');

        $uid = $this->freshOrder();
        $iA = $this->itemUid($uid, 'A');
        $service->create($uid, [$iA => 1], '0', false, '', 0);
        $service->create($uid, [$iA => 1], '0', false, '', 0);

        $numbers = array_column($connection->executeQuery('SELECT number FROM tx_wscommerce_creditmemo')->fetchAllAssociative(), 'number');
        $count = (int)$connection->executeQuery('SELECT COUNT(*) FROM tx_wscommerce_creditmemo')->fetchOne();
        self::assertSame($count, count(array_unique($numbers)), 'numbers unique');
    }
}