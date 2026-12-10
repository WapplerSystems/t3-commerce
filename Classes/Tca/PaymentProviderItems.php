<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tca;

use WapplerSystems\Commerce\Payment\PaymentProviderRegistry;

/** Payment providers for the select of payment methods: every registered provider (built-in and packages). */
final readonly class PaymentProviderItems
{
    public function __construct(private PaymentProviderRegistry $registry) {}

    public function addItems(array &$params): void
    {
        // v14 passes SelectItem objects (ArrayAccess), not plain arrays
        $present = array_map(static fn(array|\ArrayAccess $item) => $item['value'] ?? null, $params['items']);
        foreach ($this->registry->all() as $identifier => $provider) {
            if (!in_array($identifier, $present, true)) {
                $params['items'][] = ['label' => $provider->getLabel(), 'value' => $identifier];
            }
        }
    }
}
