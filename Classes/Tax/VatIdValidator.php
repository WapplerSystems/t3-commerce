<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tax;

use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Http\RequestFactory;

/**
 * EU VAT identification numbers (Magento: "Validate VAT Number"): format per member state, then the EU service VIES.
 *
 * Results: valid, invalid (format or VIES says no), unavailable (VIES or the member state's service did not answer –
 * the caller decides; the checkout then charges VAT). Valid and invalid answers are cached for a day, so the
 * checkout asks VIES once per number and not on every recalculation.
 */
final class VatIdValidator
{
    public const VALID = 'valid';
    public const INVALID = 'invalid';
    public const UNAVAILABLE = 'unavailable';

    private const VIES = 'https://ec.europa.eu/taxation_customs/vies/rest-api/check-vat-number';

    /** member state prefix (Greece: EL) => national part */
    private const FORMATS = [
        'AT' => 'U\d{8}', 'BE' => '[01]\d{9}', 'BG' => '\d{9,10}', 'CY' => '\d{8}[A-Z]', 'CZ' => '\d{8,10}',
        'DE' => '\d{9}', 'DK' => '\d{8}', 'EE' => '\d{9}', 'EL' => '\d{9}', 'ES' => '[A-Z0-9]\d{7}[A-Z0-9]',
        'FI' => '\d{8}', 'FR' => '[A-HJ-NP-Z0-9]{2}\d{9}', 'HR' => '\d{11}', 'HU' => '\d{8}', 'IE' => '\d{7}[A-W][A-I]?|\d[A-Z+*]\d{5}[A-W]',
        'IT' => '\d{11}', 'LT' => '\d{9}|\d{12}', 'LU' => '\d{8}', 'LV' => '\d{11}', 'MT' => '\d{8}', 'NL' => '\d{9}B\d{2}',
        'PL' => '\d{10}', 'PT' => '\d{9}', 'RO' => '\d{2,10}', 'SE' => '\d{12}', 'SI' => '\d{8}', 'SK' => '\d{10}',
        'XI' => '\d{9}|\d{12}|GD\d{3}|HA\d{3}',
    ];

    /** @var array<string, string> */
    private array $runtime = [];

    public function __construct(
        private readonly RequestFactory $http,
        private readonly CacheManager $cacheManager,
        private readonly LoggerInterface $logger,
    ) {}

    /** EU member states by ISO code (plus XI, Northern Ireland for goods). */
    public static function isEu(string $country): bool
    {
        return isset(self::FORMATS[self::prefix(strtoupper($country))]);
    }

    /** VAT prefix of a country: ISO code, Greece EL. */
    public static function prefix(string $country): string
    {
        $country = strtoupper($country);
        return $country === 'GR' ? 'EL' : $country;
    }

    /** "de 123.456.789" → "DE123456789" */
    public static function normalize(string $vatId): string
    {
        return strtoupper((string)preg_replace('/[\s.\-\/]+/', '', $vatId));
    }

    /** Whether the number belongs to $country (prefix) and has its format. */
    public static function matchesFormat(string $vatId, string $country): bool
    {
        $vatId = self::normalize($vatId);
        $prefix = self::prefix($country);
        $format = self::FORMATS[$prefix] ?? null;
        return $format !== null && str_starts_with($vatId, $prefix) && preg_match('/^(?:' . $format . ')$/', substr($vatId, 2)) === 1;
    }

    /** @return self::VALID|self::INVALID|self::UNAVAILABLE */
    public function validate(string $vatId, string $country, bool $askVies = true): string
    {
        $vatId = self::normalize($vatId);
        if (!self::matchesFormat($vatId, $country)) {
            return self::INVALID;
        }
        if (!$askVies) {
            return self::VALID;
        }
        if (isset($this->runtime[$vatId])) {
            return $this->runtime[$vatId];
        }
        $cache = $this->cacheManager->getCache('hash');
        $key = 'wscommerce_vies_' . hash('sha256', $vatId);
        $cached = $cache->get($key);
        if (is_string($cached)) {
            return $this->runtime[$vatId] = $cached;
        }
        $result = $this->vies(substr($vatId, 0, 2), substr($vatId, 2));
        if ($result !== self::UNAVAILABLE) {
            $cache->set($key, $result, ['wscommerce_vies'], 86400);
        }
        return $this->runtime[$vatId] = $result;
    }

    private function vies(string $prefix, string $number): string
    {
        try {
            $response = $this->http->request(self::VIES, 'POST', [
                'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
                'body' => json_encode(['countryCode' => $prefix, 'vatNumber' => $number]),
                'http_errors' => false,
                'timeout' => 8,
            ]);
            $data = json_decode((string)$response->getBody(), true);
            // answer: {"valid": true|false, …}; errors also come with HTTP 200: {"actionSucceed": false, "errorWrappers": [{"error": "MS_UNAVAILABLE"}]}
            if ($response->getStatusCode() === 200 && is_array($data) && is_bool($data['valid'] ?? null)) {
                return $data['valid'] ? self::VALID : self::INVALID;
            }
            $error = is_array($data) ? (string)($data['errorWrappers'][0]['error'] ?? $data['userError'] ?? '') : '';
            if ($error === 'INVALID_INPUT') {
                return self::INVALID;
            }
            $this->logger->warning('VIES: HTTP {status} {error}', ['status' => $response->getStatusCode(), 'error' => $error]);
        } catch (\Throwable $e) {
            $this->logger->warning('VIES not reachable: {message}', ['message' => $e->getMessage()]);
        }
        return self::UNAVAILABLE;
    }
}
