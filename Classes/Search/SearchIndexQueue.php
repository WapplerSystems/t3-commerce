<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Search;

use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use WapplerSystems\Commerce\Search\Message\ReindexProductsMessage;

/**
 * Sends reindex messages – only when a site uses the product search; errors never break the caller (the next
 * rebuild repairs the index).
 */
final readonly class SearchIndexQueue
{
    public function __construct(
        private MessageBusInterface $bus,
        private ProductIndexer $indexer,
        private LoggerInterface $logger,
    ) {}

    /** @param list<int> $uids */
    public function products(array $uids): void
    {
        $uids = array_values(array_unique(array_filter(array_map('intval', $uids))));
        if ($uids !== []) {
            $this->send(new ReindexProductsMessage($uids));
        }
    }

    public function everything(): void
    {
        $this->send(new ReindexProductsMessage([]));
    }

    private function send(ReindexProductsMessage $message): void
    {
        try {
            if ($this->indexer->sites() !== []) {
                $this->bus->dispatch($message);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Search reindex failed: {message}', ['message' => $e->getMessage()]);
        }
    }
}
