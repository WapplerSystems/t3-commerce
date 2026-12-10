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

    /**
     * Methods for a delivery country and the weight of the parcel: a method with weight rates is left out when the
     * weight is above its last step.
     *
     * @param list<int> $storagePids
     * @return list<array<string, mixed>>
     */
    public function findAvailableForWeight(array $storagePids, string $country, string $weight): array
    {
        return array_values(array_filter(
            $this->findAvailable($storagePids, $country),
            static fn(array $row) => (bool)$row['pickup'] || self::weightPrice($row, $weight) !== false
        ));
    }

    /**
     * Shipping costs: free from "free_from" (goods value, gross as displayed) on; otherwise the price of the weight step
     * (weight rates), or the flat price.
     */
    public static function cost(array $method, Amount $goods, string $weight = '0'): Amount
    {
        $freeFrom = $method['free_from'] ?? null;
        if ($freeFrom !== null && $freeFrom !== '' && !$goods->isLessThan(new Amount((string)$freeFrom))) {
            return Amount::zero();
        }
        $byWeight = self::weightPrice($method, $weight);
        return is_string($byWeight) ? new Amount($byWeight) : new Amount((string)($method['price'] ?? '0'));
    }

    /**
     * Price of the first step whose "up to" weight is not exceeded. null = the method has no weight rates,
     * false = heavier than the last step (method not available).
     */
    public static function weightPrice(array $method, string $weight): string|false|null
    {
        $rates = self::parseRates((string)($method['weight_rates'] ?? ''));
        if ($rates === null || $rates === []) {
            return null;
        }
        foreach ($rates as [$upTo, $price]) {
            if (bccomp($weight, $upTo, 4) <= 0) {
                return $price;
            }
        }
        return false;
    }

    /**
     * "up to kg = price" per line, sorted by weight. Separator "=", ":" or ";", decimal comma allowed.
     *
     * @return list<array{0: string, 1: string}>|null null if a line is invalid
     */
    public static function parseRates(string $text): ?array
    {
        $rates = [];
        foreach (preg_split('/\R/', trim($text)) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (!preg_match('/^(\d+(?:[.,]\d+)?)\s*(?:kg)?\s*[=:;]\s*(\d+(?:[.,]\d+)?)$/i', $line, $m)) {
                return null;
            }
            $rates[] = [str_replace(',', '.', $m[1]), str_replace(',', '.', $m[2])];
        }
        usort($rates, static fn(array $a, array $b) => bccomp($a[0], $b[0], 4));
        return $rates;
    }
}
