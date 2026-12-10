<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Search\Message;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use WapplerSystems\Commerce\Message\OrderStatusChangedMessage;
use WapplerSystems\Commerce\Message\StockChangedMessage;
use WapplerSystems\Commerce\Order\OrderRepository;
use WapplerSystems\Commerce\Search\ProductIndexer;

/** Stock changed by an order or a cancellation: availability ("in stock") in the index. */
final readonly class ReindexOnOrderChanges
{
    public function __construct(
        private ProductIndexer $indexer,
        private OrderRepository $orders,
    ) {}

    #[AsMessageHandler]
    public function stockChanged(StockChangedMessage $message): void
    {
        if ($this->indexer->sites() !== []) {
            $this->indexer->update(array_keys($message->remaining));
        }
    }

    #[AsMessageHandler]
    public function orderChanged(OrderStatusChangedMessage $message): void
    {
        if ($message->field !== 'status' || $message->to !== 'canceled' || $this->indexer->sites() === []) {
            return;
        }
        $this->indexer->update(array_map(static fn(array $item) => (int)$item['product'], $this->orders->findItems($message->orderUid)));
    }
}
