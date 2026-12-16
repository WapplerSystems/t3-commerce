<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Pricing\PriceIndex;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use WapplerSystems\Commerce\Message\StockChangedMessage;
use WapplerSystems\Commerce\Search\Message\ReindexProductsMessage;

/**
 * Keeps the price index current: changed products are recomputed at once (synchronously with the default message
 * routing, by the worker with a queue). A global change ([] = everything) only empties the index – refilling all
 * products would slow down the save; wscommerce:price:index --due does it in portions.
 */
final readonly class ReindexPricesHandler
{
    public function __construct(private PriceIndexer $indexer) {}

    #[AsMessageHandler]
    public function products(ReindexProductsMessage $message): void
    {
        if ($message->products !== []) {
            $this->indexer->reindex($message->products);
        }
    }

    /** An order sold the last piece: availability on the cards changes. */
    #[AsMessageHandler]
    public function stock(StockChangedMessage $message): void
    {
        $soldOut = array_keys(array_filter($message->remaining, static fn($stock) => (int)$stock <= 0));
        if ($soldOut !== []) {
            $this->indexer->reindex(array_map('intval', $soldOut));
        }
    }
}
