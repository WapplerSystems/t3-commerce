<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Shipping;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteSettings;
use WapplerSystems\Commerce\Order\OrderWorkflow;
use WapplerSystems\Commerce\Refund\CreditMemoService;
use WapplerSystems\Commerce\Shipping\Exception\ShipmentException;
use WapplerSystems\Commerce\Shipping\ShipmentRepository;
use WapplerSystems\Commerce\Shipping\ShipmentService;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/**
 * Partial shipment orchestration: shippable items, allowed item/quantity combinations, shipment numbering,
 * order status transitions, tracking aggregation, refund influence, manual shipments, canceled order refusal
 * and carrier tracking URL parsing from site settings.
 */
final class ShipmentTest extends CommerceTestCase
{
    private ?array $orderTemplate = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser();
    }

    /**
     * Creates a valid order row as a template by actually placing an order through the checkout.
     * This template provides the complete column set required for manual fixture inserts.
     */
    private function orderTemplate(): array
    {
        if ($this->orderTemplate === null) {
            $this->orderTemplate = $this->placeOrder(['DEMO-TASSE-01' => 1]);
        }
        return $this->orderTemplate;
    }

    /**
     * Inserts a custom order with a physical line (A, 3×10.00, 8.1% tax) and a virtual line (B, 1×10.00, 2.6% tax),
     * matching the throwaway script's fixture data exactly.
     */
    private function createFixtureOrder(string $paymentStatus = 'paid'): int
    {
        $template = $this->orderTemplate();
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order');

        $row = $template;
        unset($row['uid']);

        $number = 'CMTEST-' . bin2hex(random_bytes(3));
        $connection->insert('tx_wscommerce_order', array_merge($row, [
            'pid' => $template['pid'],
            'order_number' => $number,
            'invoice_number' => '',
            'status' => 'new',
            'payment_status' => $paymentStatus,
            'email' => 'versand@mailtest.wappler.systems',
            'tracking_number' => '',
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
            'tax_breakdown' => json_encode([
                ['rate' => '2.6', 'amount' => '0.25'],
                ['rate' => '8.1', 'amount' => '2.69'],
            ]),
            'site' => 'main',
            'fe_user' => 0,
        ]));
        $uid = (int)$connection->lastInsertId();

        $base = [
            'order_uid' => $uid,
            'parent_product' => 0,
            'product_type' => 'simple',
            'details' => '',
            'options' => '',
            'downloadable_links' => '',
        ];
        $connection->insert('tx_wscommerce_order_item', $base + [
            'product' => $this->productUid('DEMO-TASSE-01'),
            'sku' => 'A',
            'title' => 'Tasse',
            'quantity' => 3,
            'unit_price' => '10.00',
            'row_total' => '30.00',
            'discount_amount' => '3.00',
            'tax_rate' => '8.1',
            'tax_amount' => '2.02',
        ]);
        $connection->insert('tx_wscommerce_order_item', ['product_type' => 'virtual'] + $base + [
            'product' => 0,
            'sku' => 'B',
            'title' => 'Buch',
            'quantity' => 1,
            'unit_price' => '10.00',
            'row_total' => '10.00',
            'discount_amount' => '0',
            'tax_rate' => '2.6',
            'tax_amount' => '0.25',
        ]);

        return $uid;
    }

    /**
     * Returns order items keyed by SKU: [sku => item uid].
     */
    private function orderItems(int $orderUid): array
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order_item');
        $rows = $connection->select(['uid', 'sku'], 'tx_wscommerce_order_item', ['order_uid' => $orderUid])
            ->fetchAllAssociative();
        return array_column($rows, 'uid', 'sku');
    }

    /**
     * Fetches the full order row.
     */
    private function orderRow(int $orderUid): array
    {
        return $this->row('tx_wscommerce_order', ['uid' => $orderUid]);
    }

    /**
     * Captures ShipmentException reason from a callable.
     */
    private function shipmentReason(callable $fn): ?string
    {
        try {
            $fn();
            return null;
        } catch (ShipmentException $e) {
            return $e->reason;
        }
    }

    /**
     * Main partial shipment flow: only physical items are shippable, quantity validation,
     * partial shipments cause status transitions and tracking aggregation, refunds reduce open quantities.
     */
    #[Test]
    public function partialShipmentFlow(): void
    {
        $shipments = $this->get(ShipmentService::class);
        $repo = $this->get(ShipmentRepository::class);
        $creditMemoService = $this->get(CreditMemoService::class);

        $uid = $this->createFixtureOrder();
        $items = $this->orderItems($uid);
        $order = fn (int $uid) => $this->orderRow($uid);

        $shippable = $shipments->shippable($order($uid));
        self::assertSame(
            [array_keys($shippable), $shippable[$items['A']]['remaining'] ?? null],
            [[$items['A']], 3],
            'only the physical line is shippable, 3 open'
        );

        self::assertSame('empty', $this->shipmentReason(fn () => $shipments->create($uid, [], '', '', '', false, null)), 'nothing chosen');
        self::assertSame('unknown_item', $this->shipmentReason(fn () => $shipments->create($uid, [$items['B'] => 1], '', '', '', false, null)), 'virtual line refused');
        self::assertSame('too_many', $this->shipmentReason(fn () => $shipments->create($uid, [$items['A'] => 4], '', '', '', false, null)), 'more than open');

        $r1 = $shipments->create($uid, [$items['A'] => 1], 'DHL', 'TRK1', 'Rest folgt', true, null);
        self::assertSame(
            [$r1['shipment']['number'], $r1['complete'], $order($uid)['status'], $order($uid)['tracking_number']],
            [$order($uid)['order_number'] . '-1', false, 'processing', 'TRK1'],
            'shipment 1: number, partial, order new → processing, tracking on the order'
        );

        $creditMemoService->create($uid, [$items['A'] => 1], '0', false, '', 0);
        self::assertSame(
            1,
            $shipments->shippable($order($uid))[$items['A']]['remaining'],
            'refunded piece is not shipped any more: 1 open'
        );

        $r2 = $shipments->create($uid, [$items['A'] => 1], 'Post CH', 'TRK2', '', true, null);
        $o = $order($uid);
        self::assertSame(
            [$r2['complete'], $o['status'], (int)$o['shipped_at'] > 0, $o['tracking_number']],
            [true, 'shipped', true, 'TRK1, TRK2'],
            'shipment 2 completes: status shipped, shipped_at, both tracking numbers'
        );

        $shipmentList = $repo->findForOrder($uid);
        self::assertSame(
            [[1, 1], [2, 1]],
            array_map(fn ($x) => [$x['sequence'], array_sum(array_column($x['items'], 'quantity'))], $shipmentList),
            'two shipments with their items'
        );

        self::assertSame(0, $shipments->remaining($o), 'nothing left');

        $history = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order_history')
            ->select(['new_value'], 'tx_wscommerce_order_history', ['order_uid' => $uid], [], ['uid' => 'ASC'])
            ->fetchAllAssociative();
        self::assertSame(
            ['processing', 'shipped'],
            array_column($history, 'new_value'),
            'history: processing, shipped by the shipments'
        );

        $subjects = $this->mailSubjects();
        self::assertSame(
            [
                count(array_filter($subjects, fn ($s) => str_contains($s, 'Teil'))),
                count(array_filter($subjects, fn ($s) => str_contains($s, 'wurde versendet') && !str_contains($s, 'Teil'))),
                count(array_filter($subjects, fn ($s) => str_contains($s, 'unterwegs'))),
            ],
            [1, 1, 0],
            'mails: one partial, one final shipment mail, no extra status mail'
        );
    }

    /**
     * When the editor manually sets the order status to "shipped", a single shipment is created with all
     * remaining physical items and the tracking number from the order.
     */
    #[Test]
    public function manualStatusShippedCreatesOneShipmentWithAllPiecesAndTracking(): void
    {
        $uid = $this->createFixtureOrder();
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_order');
        $connection->update('tx_wscommerce_order', ['tracking_number' => 'MAN-1'], ['uid' => $uid]);

        $this->get(OrderWorkflow::class)->changeBySystem($uid, 'status', 'shipped', 'test');

        $list = $this->get(ShipmentRepository::class)->findForOrder($uid);
        self::assertSame(
            [1, 3, 'MAN-1', 'shipped'],
            [count($list), $list[0]['items'][0]['quantity'] ?? null, $list[0]['tracking_number'] ?? null, $this->orderRow($uid)['status']],
            'status shipped by hand → one shipment with all 3 pieces and the tracking number'
        );
    }

    /**
     * Orders with status "canceled" cannot be shipped.
     */
    #[Test]
    public function canceledOrderCannotBeShipped(): void
    {
        $uid = $this->createFixtureOrder();
        $items = $this->orderItems($uid);

        $this->get(OrderWorkflow::class)->changeBySystem($uid, 'status', 'canceled', 'test');

        $shipments = $this->get(ShipmentService::class);
        self::assertSame(
            'status',
            $this->shipmentReason(fn () => $shipments->create($uid, [$items['A'] => 1], '', '', '', false, null)),
            'canceled → refused'
        );
    }

    /**
     * The carrier definitions in the site settings are parsed case-insensitively and build tracking URLs.
     */
    #[Test]
    public function trackingUrlAndCarriersFromConfiguration(): void
    {
        $site = $this->site();
        $siteSettings = $site->getSettings()->getAll();
        $siteSettings['commerce']['shipping']['carriers'] = 'DHL|https://track.example/{number}; Post CH|https://post.example/q/{number}';
        $carrierSite = new Site(
            'main',
            $site->getRootPageId(),
            $site->getConfiguration(),
            SiteSettings::createFromSettingsTree($siteSettings)
        );

        self::assertSame(
            [
                ShipmentService::trackingUrl($carrierSite, 'dhl', 'A 1'),
                ShipmentService::trackingUrl($carrierSite, 'UPS', 'X'),
                array_keys(ShipmentService::carriers($carrierSite)),
            ],
            ['https://track.example/A%201', '', ['DHL', 'Post CH']],
            'tracking url per carrier (case-insensitive), unknown carrier none'
        );
    }
}