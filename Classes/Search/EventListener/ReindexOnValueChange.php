<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Search\EventListener;

use TYPO3\CMS\Core\Attribute\AsEventListener;
use WapplerSystems\Commerce\Product\Event\ProductValuesChangedEvent;
use WapplerSystems\Commerce\Search\SearchIndexQueue;

/** Attribute values saved through ProductValueService (module, import, API). */
#[AsEventListener(identifier: 'ws-commerce/search-reindex-values')]
final readonly class ReindexOnValueChange
{
    public function __construct(private SearchIndexQueue $queue) {}

    public function __invoke(ProductValuesChangedEvent $event): void
    {
        $this->queue->products([$event->product]);
    }
}
