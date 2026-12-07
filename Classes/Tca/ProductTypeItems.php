<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tca;

use WapplerSystems\Commerce\ProductType\ProductTypeRegistry;

/**
 * itemsProcFunc for product_type: adds product types registered by other extensions. The six built-in types
 * stay as static TCA items, so labels also resolve where itemsProcFunc is not evaluated (lists, history).
 * A type without a TCA "types" entry falls back to the first type's form; add one in TCA/Overrides.
 */
final readonly class ProductTypeItems
{
    public function __construct(private ProductTypeRegistry $registry) {}

    public function addItems(array &$params): void
    {
        // v14 passes SelectItem objects (ArrayAccess), not plain arrays: array_column() would find nothing
        $present = array_map(static fn(array|\ArrayAccess $item) => $item['value'] ?? null, $params['items']);
        foreach ($this->registry->all() as $identifier => $type) {
            if (!in_array($identifier, $present, true)) {
                $params['items'][] = ['label' => $type->getLabel(), 'value' => $identifier];
            }
        }
    }
}
