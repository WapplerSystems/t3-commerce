<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Message\EventListener;

use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use WapplerSystems\Commerce\Message\CommerceMessage;
use WapplerSystems\Commerce\Message\OrderPlacedMessage;
use WapplerSystems\Commerce\Message\OrderStatusChangedMessage;
use WapplerSystems\Commerce\Message\StockChangedMessage;
use WapplerSystems\Commerce\Order\Event\AfterStockBookedEvent;
use WapplerSystems\Commerce\Order\Event\OrderPlacedEvent;
use WapplerSystems\Commerce\Order\Event\OrderStatusChangedEvent;
use WapplerSystems\Commerce\Order\Event\PaymentStatusChangedEvent;

/**
 * Puts the shop's events (after the commit) on the message bus. A failing synchronous handler is logged and never
 * breaks the checkout or the backend action – the order is stored either way.
 */
final readonly class DispatchCommerceMessages
{
    public function __construct(
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
    ) {}

    #[AsEventListener(identifier: 'ws-commerce/message-order-placed')]
    public function orderPlaced(OrderPlacedEvent $event): void
    {
        $this->send(new OrderPlacedMessage((int)$event->order['uid'], (string)$event->order['order_number'], (string)$event->order['site']));
    }

    #[AsEventListener(identifier: 'ws-commerce/message-order-status')]
    public function orderStatusChanged(OrderStatusChangedEvent $event): void
    {
        $this->send(new OrderStatusChangedMessage((int)$event->order['uid'], (string)$event->order['order_number'], 'status', $event->oldStatus, $event->newStatus));
    }

    #[AsEventListener(identifier: 'ws-commerce/message-payment-status')]
    public function paymentStatusChanged(PaymentStatusChangedEvent $event): void
    {
        $this->send(new OrderStatusChangedMessage((int)$event->order['uid'], (string)$event->order['order_number'], 'payment_status', $event->oldStatus, $event->newStatus));
    }

    #[AsEventListener(identifier: 'ws-commerce/message-stock')]
    public function stockBooked(AfterStockBookedEvent $event): void
    {
        $this->send(new StockChangedMessage((int)$event->order['uid'], $event->remaining, array_map(static fn(array $p) => (int)$p['uid'], $event->lowStock)));
    }

    #[AsEventListener(identifier: 'ws-commerce/message-credit-memo')]
    public function creditMemoCreated(\WapplerSystems\Commerce\Refund\Event\CreditMemoCreatedEvent $event): void
    {
        $this->send(new \WapplerSystems\Commerce\Message\CreditMemoCreatedMessage((int)$event->memo['uid'], (int)$event->order['uid'], (string)$event->memo['number'], (string)$event->memo['grand_total']));
    }

    #[AsEventListener(identifier: 'ws-commerce/message-return')]
    public function returnStatusChanged(\WapplerSystems\Commerce\Returns\Event\ReturnStatusChangedEvent $event): void
    {
        $this->send(new \WapplerSystems\Commerce\Message\ReturnStatusChangedMessage((int)$event->return['uid'], (int)$event->order['uid'], (string)$event->return['number'], $event->newStatus));
    }

    private function send(CommerceMessage $message): void
    {
        try {
            $this->bus->dispatch($message);
        } catch (\Throwable $e) {
            $this->logger->error('Commerce message {message} failed: {error}', ['message' => $message::class, 'error' => $e->getMessage()]);
        }
    }
}
