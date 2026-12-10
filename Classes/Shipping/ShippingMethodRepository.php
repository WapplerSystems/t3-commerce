<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Shipping;

use WapplerSystems\Commerce\Checkout\MethodRecordRepository;
use WapplerSystems\Commerce\Pricing\Amount;

final class ShippingMethodRepository extends MethodRecordRepository
{
    private const TABLE = 'tx_wscommerce_domain_model_shippingmethod';

    /**
     * Methods for a delivery country. Pickup methods are offered for every country of the billing address.
     *
     * @param list<int> $storagePids
     * @return list<array<string, mixed>>
     */
    public function findAvailable(array $storagePids, string $country): array
    {
        return array_values(array_filter(
            $this->findVisible(self::TABLE, $storagePids),
            static fn(array $row) => (bool)$row['pickup'] || self::allowsCountry($row, $country)
        ));
    }

    /** Shipping costs for the value of the goods (gross as displayed): free from "free_from" on. */
    public static function cost(array $method, Amount $goods): Amount
    {
        $freeFrom = $method['free_from'] ?? null;
        if ($freeFrom !== null && $freeFrom !== '' && !$goods->isLessThan(new Amount((string)$freeFrom))) {
            return Amount::zero();
        }
        return new Amount((string)($method['price'] ?? '0'));
    }
}
