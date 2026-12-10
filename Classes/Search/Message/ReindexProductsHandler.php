<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Search\Message;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use WapplerSystems\Commerce\Search\ProductIndexer;

#[AsMessageHandler]
final readonly class ReindexProductsHandler
{
    public function __construct(private ProductIndexer $indexer) {}

    public function __invoke(ReindexProductsMessage $message): void
    {
        if ($this->indexer->sites() === []) {
            return; // no site with product search
        }
        $message->products === [] ? $this->indexer->rebuild() : $this->indexer->update($message->products);
    }
}
