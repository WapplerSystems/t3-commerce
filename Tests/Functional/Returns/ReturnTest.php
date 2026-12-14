<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Returns;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Site\Entity\Site;
use WapplerSystems\Commerce\Refund\CreditMemoService;
use WapplerSystems\Commerce\Returns\Exception\ReturnException;
use WapplerSystems\Commerce\Returns\ReturnRepository;
use WapplerSystems\Commerce\Returns\ReturnService;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Return requests: returnable rules, request/reject/approve/complete lifecycle with credit memos,
 * and the case where a manual credit memo already consumed the requested quantity.
 */
final class ReturnTest extends CommerceTestCase
{
    /** returns as on the demo shop: enabled, 30 days after shipping */
    protected function siteSettings(): array
    {
        return ['returns' => ['enabled' => true, 'days' => 30]];
    }

    private const FE_USER = 987654;

    private ReturnService $service;
    private ReturnRepository $returns;
    private CreditMemoService $creditMemoService;
    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser();
        $this->service = $this->get(ReturnService::class);
        $this->returns = $this->get(ReturnRepository::class);
        $this->creditMemoService = $this->get(CreditMemoService::class);
        $this->site = $this->site();
    }

    private function reason(callable $fn): ?string
    {
        try {
            $fn();
            return null;
        } catch (ReturnException $e) {
            return $e->reason;
        }
    }

    private function stock(string $sku): int
    {
        return (int)$this->row('tx_wscommerce_domain_model_product', ['uid' => $this->productUid($sku)])['stock'];
    }

    /**
     * Places a real order with the given items, then updates it to the state the script’s fixture inserted by hand.
     */
    private function createOrderWithItems(array $items, string $status = 'shipped', int $shippedAgo = 86400, int $feUser = self::FE_USER): array
    {
        $order = $this->placeOrder($items);
        $uid = (int)$order['uid'];

        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order')->update(
            'tx_wscommerce_order',
            [
                'status' => $status,
                'payment_status' => 'paid',
                'paid_at' => time(),
                'shipped_at' => $shippedAgo >= 0 ? time() - $shippedAgo : 0,
                'completed_at' => 0,
                'canceled_at' => 0,
                'fe_user' => $feUser,
                'email' => 'return-test@mailtest.invalid',
            ],
            ['uid' => $uid]
        );

        $fresh = $this->row('tx_wscommerce_order', ['uid' => $uid]);
        self::assertIsArray($fresh);
        return $fresh;
    }

    /** @return array<string, int> SKU => order item uid */
    private function orderItems(int $orderUid): array
    {
        $rows = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order_item')
            ->select(['uid', 'sku'], 'tx_wscommerce_order_item', ['order_uid' => $orderUid])
            ->fetchAllAssociative();

        $items = [];
        foreach ($rows as $row) {
            $items[$row['sku']] = (int)$row['uid'];
        }
        return $items;
    }

    #[Test]
    public function returnableRules(): void
    {
        $processing = $this->createOrderWithItems(['DEMO-TASSE-01' => 3, 'DEMO-KURS-GRUND' => 1], 'processing', -1);
        self::assertSame('not_shipped', $this->service->returnable($processing, $this->site)['reason'], 'not shipped → not allowed');

        $expired = $this->createOrderWithItems(['DEMO-TASSE-01' => 3, 'DEMO-KURS-GRUND' => 1], 'shipped', 40 * 86400);
        self::assertSame('expired', $this->service->returnable($expired, $this->site)['reason'], 'shipped 40 days ago, 30 days → expired');

        $order = $this->createOrderWithItems(['DEMO-TASSE-01' => 3, 'DEMO-KURS-GRUND' => 1]);
        $items = $this->orderItems((int)$order['uid']);
        $physicalUid = $items['DEMO-TASSE-01'];

        $r = $this->service->returnable($order, $this->site);
        self::assertSame(
            [true, [$physicalUid], 3],
            [$r['allowed'], array_keys($r['items']), $r['items'][$physicalUid]['quantity'] ?? null],
            'shipped: allowed, only physical item, 3 pieces'
        );
        self::assertSame(
            (int)$order['shipped_at'] + 30 * 86400,
            $r['until'],
            'until = shipped + 30 days'
        );
    }

    #[Test]
    public function requestRejectApproveCompleteLifecycle(): void
    {
        $order = $this->createOrderWithItems(['DEMO-TASSE-01' => 3, 'DEMO-KURS-GRUND' => 1]);
        $orderUid = (int)$order['uid'];
        $items = $this->orderItems($orderUid);
        $physicalUid = $items['DEMO-TASSE-01'];
        $virtualUid = $items['DEMO-KURS-GRUND'];
        $site = $this->site;
        $feUser = self::FE_USER;
        $adminUid = (int)$GLOBALS['BE_USER']->user['uid'];

        self::assertSame('not_found', $this->reason(fn() => $this->service->request($orderUid, 1, $site, [$physicalUid => 1], 'damaged', '')), 'foreign customer');
        self::assertSame('empty', $this->reason(fn() => $this->service->request($orderUid, $feUser, $site, [], 'damaged', '')), 'no quantity');
        self::assertSame('reason', $this->reason(fn() => $this->service->request($orderUid, $feUser, $site, [$physicalUid => 1], 'hack', '')), 'unknown reason');
        self::assertSame('unknown_item', $this->reason(fn() => $this->service->request($orderUid, $feUser, $site, [$virtualUid => 1], 'damaged', '')), 'virtual item');
        self::assertSame('too_many', $this->reason(fn() => $this->service->request($orderUid, $feUser, $site, [$physicalUid => 4], 'damaged', '')), 'too many');

        $ret1 = $this->service->request($orderUid, $feUser, $site, [$physicalUid => 2], 'damaged', 'Henkel ab');
        self::assertSame(
            ['requested', true, 2, 'Henkel ab'],
            [$ret1['status'], (bool)preg_match('/^RMA-\d{6}$/', $ret1['number']), $ret1['lines'][0]['quantity'], $ret1['comment']],
            'requested, number RMA-'
        );

        $returnable = $this->service->returnable($this->row('tx_wscommerce_order', ['uid' => $orderUid]), $site);
        self::assertSame(1, $returnable['items'][$physicalUid]['quantity'], 'open pieces are not returnable again');
        self::assertSame('too_many', $this->reason(fn() => $this->service->request($orderUid, $feUser, $site, [$physicalUid => 2], 'other', '')), 'second request over the rest refused');

        $ret2 = $this->service->request($orderUid, $feUser, $site, [$physicalUid => 1], 'no_longer_needed', '');
        self::assertSame('answer_required', $this->reason(fn() => $this->service->reject((int)$ret2['uid'], ' ', $adminUid, false)), 'reject without answer');

        $res = $this->service->reject((int)$ret2['uid'], 'Nach 30 Tagen nicht mehr möglich', $adminUid, true);
        self::assertSame(['rejected', null], [$res['return']['status'], $res['mailError']], 'rejected + mail ok');

        $returnable = $this->service->returnable($this->row('tx_wscommerce_order', ['uid' => $orderUid]), $site);
        self::assertSame(1, $returnable['items'][$physicalUid]['quantity'], 'rejected pieces free again');
        self::assertSame('changed_meanwhile', $this->reason(fn() => $this->service->reject((int)$ret2['uid'], 'x', $adminUid, false)), 'reject twice');

        $res = $this->service->approve((int)$ret1['uid'], "Bitte an: Lager, 8000 Zürich", $adminUid, true);
        self::assertSame(['approved', "Bitte an: Lager, 8000 Zürich"], [$res['return']['status'], $res['return']['answer']], 'approved');
        self::assertSame('changed_meanwhile', $this->reason(fn() => $this->service->approve((int)$ret1['uid'], '', $adminUid, false)), 'approve twice');

        $s0 = $this->stock('DEMO-TASSE-01');
        $res = $this->service->complete((int)$ret1['uid'], true, '0', $adminUid, true);

        // The script’s manual item was 10.00; the demo catalog price for DEMO-TASSE-01 is used here.
        $unitPrice = (float)$this->row('tx_wscommerce_order_item', ['order_uid' => $orderUid, 'sku' => 'DEMO-TASSE-01'])['unit_price'];
        $expectedMemoTotal = number_format($unitPrice * 2, 2, '.', '');
        $memoUid = (int)$res['memo']['uid'];

        self::assertSame(
            ['completed', $expectedMemoTotal, (int)$ret1['uid'], true, null],
            [
                $res['return']['status'],
                $res['memo']['grand_total'],
                (int)$res['memo']['return_uid'],
                (int)$res['return']['creditmemo_uid'] === $memoUid,
                $res['mailError'],
            ],
            'completed with memo 2 × unit price = ' . $expectedMemoTotal
        );
        self::assertSame($s0 + 2, $this->stock('DEMO-TASSE-01'), 'restocked 2');
        self::assertSame('changed_meanwhile', $this->reason(fn() => $this->service->complete((int)$ret1['uid'], true, '0', $adminUid, false)), 'complete twice');

        $returnable = $this->service->returnable($this->row('tx_wscommerce_order', ['uid' => $orderUid]), $site);
        self::assertSame(1, $returnable['items'][$physicalUid]['quantity'], 'refunded pieces not returnable');
    }

    #[Test]
    public function completeWithManualRefundInBetweenLeavesReturnOpen(): void
    {
        $order = $this->createOrderWithItems(['DEMO-TASSE-01' => 3, 'DEMO-KURS-GRUND' => 1]);
        $orderUid = (int)$order['uid'];
        $items = $this->orderItems($orderUid);
        $physicalUid = $items['DEMO-TASSE-01'];
        $site = $this->site;
        $feUser = self::FE_USER;
        $adminUid = (int)$GLOBALS['BE_USER']->user['uid'];

        // Consume 2 pieces with a completed return so exactly one piece remains returnable.
        $ret1 = $this->service->request($orderUid, $feUser, $site, [$physicalUid => 2], 'damaged', '');
        $this->service->approve((int)$ret1['uid'], 'ok', $adminUid, true);
        $this->service->complete((int)$ret1['uid'], true, '0', $adminUid, true);

        $ret3 = $this->service->request($orderUid, $feUser, $site, [$physicalUid => 1], 'other', '');
        $this->creditMemoService->create($orderUid, [$physicalUid => 1], '0', false, 'by hand', $adminUid);

        self::assertSame('nothing_refundable', $this->reason(fn() => $this->service->complete((int)$ret3['uid'], true, '0', $adminUid, false)), 'nothing refundable');
        self::assertSame('requested', $this->returns->findByUid((int)$ret3['uid'])['status'], 'return stays requested');
        self::assertSame('nothing_left', $this->service->returnable($this->row('tx_wscommerce_order', ['uid' => $orderUid]), $site)['reason'], 'nothing left to return');
        self::assertSame([$orderUid => 1], $this->returns->countOpen([$orderUid]), 'open count');
    }
}