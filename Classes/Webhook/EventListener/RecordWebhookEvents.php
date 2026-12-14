<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Webhook\EventListener;

use TYPO3\CMS\Core\Attribute\AsEventListener;
use WapplerSystems\Commerce\Api\Endpoint\OrderEndpoint;
use WapplerSystems\Commerce\Order\Event\AfterStockBookedEvent;
use WapplerSystems\Commerce\Order\Event\OrderPlacedEvent;
use WapplerSystems\Commerce\Order\Event\OrderStatusChangedEvent;
use WapplerSystems\Commerce\Order\Event\PaymentStatusChangedEvent;
use WapplerSystems\Commerce\Order\OrderRepository;
use WapplerSystems\Commerce\Refund\Event\CreditMemoCreatedEvent;
use WapplerSystems\Commerce\Returns\Event\ReturnStatusChangedEvent;
use WapplerSystems\Commerce\Shipping\Event\ShipmentCreatedEvent;
use WapplerSystems\Commerce\Webhook\WebhookRecorder;

/**
 * Shop events → webhook deliveries. Order data in the format of the API (GET /v1/orders/{number}), read again from
 * the database so the payload shows the state after the change.
 */
final readonly class RecordWebhookEvents
{
    public function __construct(
        private WebhookRecorder $recorder,
        private OrderRepository $orders,
        private OrderEndpoint $presenter,
    ) {}

    #[AsEventListener(identifier: 'ws-commerce/webhook-order-placed')]
    public function orderPlaced(OrderPlacedEvent $event): void
    {
        $this->record('order.placed', $event->order, []);
    }

    #[AsEventListener(identifier: 'ws-commerce/webhook-order-status')]
    public function orderStatusChanged(OrderStatusChangedEvent $event): void
    {
        $this->record('order.status_changed', $event->order, ['from' => $event->oldStatus, 'to' => $event->newStatus]);
    }

    #[AsEventListener(identifier: 'ws-commerce/webhook-payment-status')]
    public function paymentStatusChanged(PaymentStatusChangedEvent $event): void
    {
        $this->record('order.payment_status_changed', $event->order, ['from' => $event->oldStatus, 'to' => $event->newStatus]);
    }

    #[AsEventListener(identifier: 'ws-commerce/webhook-shipment')]
    public function shipmentCreated(ShipmentCreatedEvent $event): void
    {
        $this->record('shipment.created', $event->order, ['shipment' => $this->presenter->presentShipment($event->shipment), 'complete' => $event->complete]);
    }

    #[AsEventListener(identifier: 'ws-commerce/webhook-credit-memo')]
    public function creditMemoCreated(CreditMemoCreatedEvent $event): void
    {
        $this->record('credit_memo.created', $event->order, ['credit_memo' => [
            'number' => (string)$event->memo['number'],
            'grand_total' => bcadd((string)($event->memo['grand_total'] ?? '0'), '0', 2),
            'items' => array_map(static fn(array $i) => ['sku' => (string)($i['sku'] ?? ''), 'quantity' => (int)($i['quantity'] ?? $i['qty'] ?? 0)], $event->items),
        ]]);
    }

    #[AsEventListener(identifier: 'ws-commerce/webhook-return')]
    public function returnStatusChanged(ReturnStatusChangedEvent $event): void
    {
        $this->record('return.status_changed', $event->order, ['return' => ['number' => (string)$event->return['number']], 'from' => $event->oldStatus, 'to' => $event->newStatus], false);
    }

    #[AsEventListener(identifier: 'ws-commerce/webhook-stock-low')]
    public function stockBooked(AfterStockBookedEvent $event): void
    {
        if ($event->lowStock === []) {
            return;
        }
        $products = array_map(static fn(array $p) => ['sku' => (string)$p['sku'], 'title' => (string)$p['title'], 'quantity' => (int)$p['stock']], $event->lowStock);
        $this->recorder->record('product.stock_low', (string)$event->order['site'], implode(', ', array_column($products, 'sku')), [
            'products' => $products,
            'order_number' => (string)$event->order['order_number'],
        ]);
    }

    /** @param bool $details full order (items, addresses …) or only number and states */
    private function record(string $type, array $order, array $data, bool $details = true): void
    {
        $fresh = $this->orders->findByUid((int)$order['uid']) ?? $order;
        $this->recorder->record($type, (string)$fresh['site'], (string)$fresh['order_number'], $data + [
            'order' => $details ? $this->presenter->present($fresh, true) : ['number' => (string)$fresh['order_number'], 'status' => (string)$fresh['status']],
        ]);
    }
}
