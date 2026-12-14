<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tax;

use Doctrine\DBAL\ArrayParameterType;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use WapplerSystems\Commerce\Address\Regions;

/**
 * Tax rate of a class for an address: the rate of its region (state / province, e.g. US sales tax), else the
 * country's own rate, else the rate for all countries (''), else 0.
 */
final class TaxRateRepository
{
    private const TABLE = 'tx_wscommerce_domain_model_taxrate';

    /** @var array<string, array<string, string>> storage key => "class|country|region" => rate */
    private array $rates = [];

    public function __construct(private readonly ConnectionPool $connectionPool) {}

    /** @param list<int> $storagePids */
    public function rate(string $taxClass, string $country, array $storagePids, string $region = ''): string
    {
        $rates = $this->load($storagePids);
        $country = strtoupper($country);
        $region = mb_strtoupper(Regions::normalize($country, $region));
        return ($region !== '' ? $rates[$taxClass . '|' . $country . '|' . $region] ?? null : null)
            ?? $rates[$taxClass . '|' . $country . '|'] ?? $rates[$taxClass . '||'] ?? '0';
    }

    /** @return array<string, string> */
    private function load(array $storagePids): array
    {
        $key = implode(',', $storagePids);
        if (!isset($this->rates[$key])) {
            $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
            $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
            $qb->select('tax_class', 'country', 'region', 'rate')->from(self::TABLE)->orderBy('uid');
            if ($storagePids !== []) {
                $qb->where($qb->expr()->in('pid', $qb->createNamedParameter($storagePids, ArrayParameterType::INTEGER)));
            }
            $this->rates[$key] = [];
            foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
                // first record wins if a class/country/region is defined twice
                $country = strtoupper((string)$row['country']);
                $region = mb_strtoupper(Regions::normalize($country, (string)($row['region'] ?? '')));
                $this->rates[$key][$row['tax_class'] . '|' . $country . '|' . $region] ??= (string)$row['rate'];
            }
        }
        return $this->rates[$key];
    }
}
