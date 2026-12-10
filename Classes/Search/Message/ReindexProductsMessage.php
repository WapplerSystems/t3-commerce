<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Search\Message;

use WapplerSystems\Commerce\Message\CommerceMessage;

/**
 * Bring the product search index up to date: these products (variants and translations map to their product), or
 * – with an empty list – everything (settings included). A CommerceMessage: routed to the database queue, indexing
 * never slows down saving in the backend or the checkout.
 */
final readonly class ReindexProductsMessage implements CommerceMessage
{
    /** @param list<int> $products empty = full rebuild */
    public function __construct(public array $products) {}
}
