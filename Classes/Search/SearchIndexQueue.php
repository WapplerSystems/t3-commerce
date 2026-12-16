<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Search;

use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use WapplerSystems\Commerce\Search\Message\ReindexProductsMessage;

/**
 * Product changes for the indexes: the price index rows of the products are removed at once (listings compute those
 * products live until they are indexed again), then a ReindexProductsMessage goes out – handled by the price index
 * and, where a site uses the product search, the search index. Errors never break the caller.
 */
final readonly class SearchIndexQueue
{
    public function __construct(
        private MessageBusInterface $bus,
        private ProductIndexer $indexer,
        private LoggerInterface $logger,
        private \WapplerSystems\Commerce\Pricing\PriceIndex\PriceIndexRepository $priceIndex,
    ) {}

    /** @param list<int> $uids */
    public function products(array $uids): void
    {
        $uids = array_values(array_unique(array_filter(array_map('intval', $uids))));
        if ($uids !== []) {
            $this->priceIndex->invalidate($uids);
            $this->send(new ReindexProductsMessage($uids));
        }
    }

    /** A global change (rules, attributes, categories): the price index is emptied and refilled by the scheduler. */
    public function everything(): void
    {
        $this->priceIndex->invalidate(null);
        $this->send(new ReindexProductsMessage([]));
    }

    private function send(ReindexProductsMessage $message): void
    {
        try {
            $this->bus->dispatch($message);
        } catch (\Throwable $e) {
            $this->logger->error('Search reindex failed: {message}', ['message' => $e->getMessage()]);
        }
    }
}
