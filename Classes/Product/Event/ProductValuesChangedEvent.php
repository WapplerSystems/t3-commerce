<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Product\Event;

/**
 * Dispatched after attribute values of a product were changed and committed. Listeners: search reindex,
 * ERP sync. $product is the default-language uid; $language the language the values were written in.
 */
final readonly class ProductValuesChangedEvent
{
    /** @param array<int, array{old: mixed, new: mixed}> $changes attribute uid => read-form values */
    public function __construct(
        public int $product,
        public int $language,
        public array $changes,
        /** store (site identifier) of store values, '' = general values */
        public string $site = '',
    ) {}
}
