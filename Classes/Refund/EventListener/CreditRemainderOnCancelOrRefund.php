<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Refund\EventListener;

use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use WapplerSystems\Commerce\Order\Event\OrderStatusChangedEvent;
use WapplerSystems\Commerce\Order\Event\PaymentStatusChangedEvent;
use WapplerSystems\Commerce\Refund\CreditMemoService;

/**
 * Every refund gets a numbered credit memo: canceling a paid order or setting its payment to "refunded" credits
 * whatever is not refunded yet (the cancellation already gave the stock back). Nothing left – nothing happens.
 *
 * Canceling an order paid online also sends the money back through the provider when it can refund. If the provider
 * refuses, no credit memo is written: the remainder stays refundable in the order module (online or offline).
 * "Refunded" set by hand means the money went back elsewhere – that memo is offline.
 */
final readonly class CreditRemainderOnCancelOrRefund
{
    public function __construct(
        private CreditMemoService $memos,
        private \WapplerSystems\Commerce\Payment\OnlineRefundService $onlineRefunds,
        private LoggerInterface $logger,
    ) {}

    #[AsEventListener(identifier: 'ws-commerce/credit-remainder-on-cancel')]
    public function canceled(OrderStatusChangedEvent $event): void
    {
        if ($event->newStatus === 'canceled' && (int)($event->order['paid_at'] ?? 0) > 0 && $event->order['payment_status'] !== 'refunded') {
            $this->credit((int)$event->order['uid'], 'Order canceled after payment', $this->onlineRefunds->options($event->order) !== null);
        }
    }

    #[AsEventListener(identifier: 'ws-commerce/credit-remainder-on-refund')]
    public function refunded(PaymentStatusChangedEvent $event): void
    {
        if ($event->newStatus === 'refunded') {
            $this->credit((int)$event->order['uid'], 'Payment refunded', false);
        }
    }

    private function credit(int $order, string $comment, bool $online): void
    {
        try {
            $this->memos->createFull($order, false, $comment, $online);
        } catch (\Throwable $e) {
            $this->logger->error('Order {order}: credit memo for the remainder failed: {message}', ['order' => $order, 'message' => $e->getMessage()]);
        }
    }
}
