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
 */
final readonly class CreditRemainderOnCancelOrRefund
{
    public function __construct(
        private CreditMemoService $memos,
        private LoggerInterface $logger,
    ) {}

    #[AsEventListener(identifier: 'ws-commerce/credit-remainder-on-cancel')]
    public function canceled(OrderStatusChangedEvent $event): void
    {
        if ($event->newStatus === 'canceled' && (int)($event->order['paid_at'] ?? 0) > 0 && $event->order['payment_status'] !== 'refunded') {
            $this->credit((int)$event->order['uid'], 'Order canceled after payment');
        }
    }

    #[AsEventListener(identifier: 'ws-commerce/credit-remainder-on-refund')]
    public function refunded(PaymentStatusChangedEvent $event): void
    {
        if ($event->newStatus === 'refunded') {
            $this->credit((int)$event->order['uid'], 'Payment refunded');
        }
    }

    private function credit(int $order, string $comment): void
    {
        try {
            $this->memos->createFull($order, false, $comment);
        } catch (\Throwable $e) {
            $this->logger->error('Order {order}: credit memo for the remainder failed: {message}', ['order' => $order, 'message' => $e->getMessage()]);
        }
    }
}
