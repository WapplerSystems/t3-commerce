<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Shipping;

use WapplerSystems\Commerce\Address\Regions;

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
    public function findAvailable(array $storagePids, string $country, string $region = ''): array
    {
        return array_values(array_filter(
            $this->findVisible(self::TABLE, $storagePids),
            static fn(array $row) => (bool)$row['pickup'] || (self::allowsCountry($row, $country) && self::allowsRegion($row, $country, $region))
        ));
    }

    /**
     * States / provinces of the method ("regions"): "AK, HI" = only these, "!AK, !HI" = all but these, empty = all.
     * Codes or names (Address\Regions); an address without region only gets methods without a positive list.
     */
    public static function allowsRegion(array $row, string $country, string $region): bool
    {
        $only = [];
        $except = [];
        foreach (array_filter(array_map('trim', explode(',', (string)($row['regions'] ?? '')))) as $entry) {
            $negated = str_starts_with($entry, '!');
            $code = mb_strtoupper(Regions::normalize($country, ltrim($entry, '! ')));
            $negated ? $except[] = $code : $only[] = $code;
        }
        $region = mb_strtoupper(Regions::normalize($country, $region));
        if ($only !== []) {
            return in_array($region, $only, true);
        }
        return !in_array($region, $except, true);
    }

    /**
     * Methods for a delivery country and the weight of the parcel: a method with weight rates is left out when the
     * weight is above its last step.
     *
     * @param list<int> $storagePids
     * @return list<array<string, mixed>>
     */
    public function findAvailableForWeight(array $storagePids, string $country, string $weight, string $region = ''): array
    {
        return array_values(array_filter(
            $this->findAvailable($storagePids, $country, $region),
            static fn(array $row) => (bool)$row['pickup'] || self::weightPrice($row, $weight) !== false
        ));
    }

    /**
     * Methods for a delivery country that can carry the shipment: limits (total / piece weight, longest edge, girth,
     * volume) not exceeded, and – with rates – not beyond the last weight or volume step.
     *
     * @param list<int> $storagePids
     * @return list<array<string, mixed>>
     */
    public function findAvailableForShipment(array $storagePids, string $country, Shipment $shipment, string $region = ''): array
    {
        return array_values(array_filter(
            $this->findAvailable($storagePids, $country, $region),
            static fn(array $row) => (bool)$row['pickup'] || self::carries($row, $shipment)
        ));
    }

    /** Within the method's limits and rate steps? Empty / 0 limit = none. */
    public static function carries(array $method, Shipment $shipment): bool
    {
        $limits = [
            'max_weight' => $shipment->weight(),
            'max_piece_weight' => $shipment->maxPieceWeight(),
            'max_length' => $shipment->maxLength(),
            'max_girth' => $shipment->maxGirth(),
            'max_volume' => $shipment->volume(),
        ];
        foreach ($limits as $field => $value) {
            $limit = (string)($method[$field] ?? '');
            if (is_numeric($limit) && bccomp($limit, '0', 4) > 0 && bccomp($value, $limit, 6) > 0) {
                return false;
            }
        }
        return self::weightPrice($method, $shipment->chargeableWeight((int)($method['volumetric_divisor'] ?? 0))) !== false
            && self::volumePrice($method, $shipment->volume()) !== false;
    }

    /**
     * Shipping costs: free from "free_from" (goods value, gross as displayed) on; otherwise the price of the weight step
     * (weight rates, with the volumetric weight when the method has a divisor) and/or the volume step – the higher of
     * the two –, or the flat price. $shipment as a weight string is the older call (weight rates only).
     */
    public static function cost(array $method, Amount $goods, string|Shipment $shipment = '0'): Amount
    {
        $freeFrom = $method['free_from'] ?? null;
        if ($freeFrom !== null && $freeFrom !== '' && !$goods->isLessThan(new Amount((string)$freeFrom))) {
            return Amount::zero();
        }
        if (is_string($shipment)) {
            $byWeight = self::weightPrice($method, $shipment);
            $byVolume = null;
        } else {
            $byWeight = self::weightPrice($method, $shipment->chargeableWeight((int)($method['volumetric_divisor'] ?? 0)));
            $byVolume = self::volumePrice($method, $shipment->volume());
        }
        $prices = array_filter([$byWeight, $byVolume, self::valuePrice($method, $goods)], 'is_string');
        if ($prices === []) {
            return new Amount((string)($method['price'] ?? '0'));
        }
        usort($prices, static fn(string $a, string $b) => bccomp($b, $a, 4));
        return new Amount($prices[0]);
    }

    /**
     * Price of the highest order value step reached ("from value = price"); null = no value rates or the goods are
     * below the first step (then the flat price applies).
     */
    public static function valuePrice(array $method, Amount $goods): ?string
    {
        $rates = self::parseRates((string)($method['value_rates'] ?? ''), '');
        $price = null;
        foreach ($rates ?? [] as [$from, $ratePrice]) {
            if (!$goods->isLessThan(new Amount($from))) {
                $price = $ratePrice;
            }
        }
        return $price;
    }

    /** Price of the first volume step ("up to m³ = price") not exceeded; null = no volume rates, false = too big. */
    public static function volumePrice(array $method, string $volume): string|false|null
    {
        $rates = self::parseRates((string)($method['volume_rates'] ?? ''), 'm3|m³');
        if ($rates === null || $rates === []) {
            return null;
        }
        foreach ($rates as [$upTo, $price]) {
            if (bccomp($volume, $upTo, 6) <= 0) {
                return $price;
            }
        }
        return false;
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
    public static function parseRates(string $text, string $unit = 'kg'): ?array
    {
        $rates = [];
        foreach (preg_split('/\R/', trim($text)) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (!preg_match('/^(\d+(?:[.,]\d+)?)\s*(?:' . $unit . ')?\s*[=:;]\s*(\d+(?:[.,]\d+)?)$/iu', $line, $m)) {
                return null;
            }
            $rates[] = [str_replace(',', '.', $m[1]), str_replace(',', '.', $m[2])];
        }
        usort($rates, static fn(array $a, array $b) => bccomp($a[0], $b[0], 4));
        return $rates;
    }
}
