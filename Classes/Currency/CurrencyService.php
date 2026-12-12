<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Currency;

use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Site\Entity\Site;
use WapplerSystems\Commerce\Store\StoreSettings;

/**
 * Display currencies (Magento: base currency + display currencies with rates).
 *
 * Prices are stored and orders charged in the store's currency (commerce.currency). Visitors may see catalog prices
 * converted into one of commerce.displayCurrencies – a guide, rounded to cents. Rates: commerce.currencyRates
 * ("EUR=0.95; USD=1.12", 1 unit of the store currency = x) wins, otherwise the ECB reference rates stored by
 * wscommerce:currency:update (cross rates over EUR).
 */
final readonly class CurrencyService
{
    public const TABLE = 'tx_wscommerce_currency_rate';
    private const ECB = 'https://www.ecb.europa.eu/stats/eurofxref/eurofxref-daily.xml';

    public function __construct(
        private ConnectionPool $connectionPool,
        private RequestFactory $http,
        private LoggerInterface $logger,
    ) {}

    /** @return list<string> display currencies of the store (without its own), ISO codes */
    public static function displayCurrencies(Site $site): array
    {
        $base = self::base($site);
        $codes = array_map(static fn(string $c) => strtoupper(trim($c)), explode(',', (string)StoreSettings::of($site)->get('commerce.displayCurrencies', '')));
        return array_values(array_unique(array_filter($codes, static fn(string $c) => preg_match('/^[A-Z]{3}$/', $c) && $c !== $base)));
    }

    public static function base(Site $site): string
    {
        return strtoupper((string)StoreSettings::of($site)->get('commerce.currency', 'EUR')) ?: 'EUR';
    }

    /**
     * Rates of the display currencies: 1 unit of the store currency = rate. Currencies without a rate are left out.
     *
     * @return array{base: string, rates: array<string, string>, updated: int}
     */
    public function rates(Site $site): array
    {
        $base = self::base($site);
        $manual = [];
        foreach (preg_split('/[;\n]+/', (string)StoreSettings::of($site)->get('commerce.currencyRates', '')) ?: [] as $entry) {
            [$code, $rate] = array_map('trim', explode('=', $entry, 2) + [1 => '']);
            $rate = str_replace(',', '.', $rate);
            if (preg_match('/^[A-Za-z]{3}$/', $code) && is_numeric($rate) && (float)$rate > 0) {
                $manual[strtoupper($code)] = $rate;
            }
        }
        $ecb = $this->ecbRates();
        $rates = [];
        $updated = 0;
        foreach (self::displayCurrencies($site) as $code) {
            if (isset($manual[$code])) {
                $rates[$code] = bcadd($manual[$code], '0', 8);
                continue;
            }
            $perEurTarget = $code === 'EUR' ? '1' : ($ecb[$code]['rate'] ?? null);
            $perEurBase = $base === 'EUR' ? '1' : ($ecb[$base]['rate'] ?? null);
            if ($perEurTarget === null || $perEurBase === null || bccomp($perEurBase, '0', 10) <= 0) {
                continue;
            }
            $rates[$code] = bcdiv($perEurTarget, $perEurBase, 8);
            $updated = max($updated, $ecb[$code]['updated'] ?? 0, $ecb[$base]['updated'] ?? 0);
        }
        return ['base' => $base, 'rates' => $rates, 'updated' => $updated];
    }

    /**
     * Fetches the ECB reference rates (per 1 EUR) and stores them.
     *
     * @return int number of currencies stored; 0 = nothing changed (not reachable or invalid answer)
     */
    public function updateFromEcb(int $now): int
    {
        try {
            $response = $this->http->request(self::ECB, 'GET', ['timeout' => 15, 'http_errors' => false]);
            $xml = $response->getStatusCode() === 200 ? @simplexml_load_string((string)$response->getBody()) : false;
        } catch (\Throwable $e) {
            $this->logger->warning('ECB rates not reachable: {message}', ['message' => $e->getMessage()]);
            return 0;
        }
        if ($xml === false) {
            $this->logger->warning('ECB rates: no valid answer');
            return 0;
        }
        $rates = [];
        foreach ($xml->xpath('//*[@currency][@rate]') ?: [] as $node) {
            $code = strtoupper((string)$node['currency']);
            $rate = (string)$node['rate'];
            if (preg_match('/^[A-Z]{3}$/', $code) && is_numeric($rate) && (float)$rate > 0) {
                $rates[$code] = $rate;
            }
        }
        return $this->store($rates, $now);
    }

    /** @param array<string, string> $rates per 1 EUR */
    public function store(array $rates, int $now): int
    {
        $connection = $this->connectionPool->getConnectionForTable(self::TABLE);
        foreach ($rates as $code => $rate) {
            $updated = $connection->update(self::TABLE, ['rate' => $rate, 'updated' => $now], ['currency' => $code]);
            if ($updated === 0) {
                $connection->insert(self::TABLE, ['currency' => $code, 'rate' => $rate, 'updated' => $now]);
            }
        }
        return count($rates);
    }

    /** @return array<string, array{rate: string, updated: int}> per 1 EUR */
    private function ecbRates(): array
    {
        $rows = $this->connectionPool->getConnectionForTable(self::TABLE)->select(['currency', 'rate', 'updated'], self::TABLE)->fetchAllAssociative();
        $result = [];
        foreach ($rows as $row) {
            $result[(string)$row['currency']] = ['rate' => (string)$row['rate'], 'updated' => (int)$row['updated']];
        }
        return $result;
    }
}
