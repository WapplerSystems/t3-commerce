<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Checkout;

use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/** Checkout configuration of a site (site settings "commerce.*", defined in the site set). */
final readonly class CheckoutSettings
{
    /**
     * @param list<int> $storagePids folders with shipping methods, payment methods, tax rates
     * @param list<string> $countries ISO codes customers can choose, in this order
     */
    public function __construct(
        public array $storagePids,
        public int $orderStoragePid,
        public array $countries,
        public bool $pricesIncludeTax,
        public string $currency,
        public string $orderNumberPrefix,
        public int $cartPid,
        public int $termsPid,
        public int $privacyPid,
        public string $mailFrom,
        public string $mailFromName,
        public string $shopEmail,
        public string $bankDetails,
        /** minimum value of the goods as decimal string, '' = none */
        public string $minimumOrderTotal = '',
        /** stock at or below which the shop gets a mail; 0 = off */
        public int $lowStockThreshold = 0,
        /** EU reverse charge for business customers with a valid VAT number in another member state */
        public bool $reverseCharge = false,
        /** country the shop ships from / is registered in (ISO), for reverse charge and the net price of gross prices */
        public string $originCountry = '',
        /** check VAT numbers with VIES (off: format check only) */
        public bool $viesCheck = true,
    ) {}

    /** @param int|null $languageId language (store view) whose overrides apply; null = of the current store */
    public static function fromSite(Site $site, ?int $languageId = null): self
    {
        $settings = \WapplerSystems\Commerce\Store\StoreSettings::of($site, $languageId);
        $get = static fn(string $key, mixed $default) => $settings->get('commerce.' . $key, $default);
        $storage = GeneralUtility::intExplode(',', (string)$get('storagePid', ''), true);
        $countries = array_values(array_unique(array_filter(array_map(
            static fn(string $c) => strtoupper(trim($c)),
            explode(',', (string)$get('countries', 'CH,LI,DE,AT'))
        ), static fn(string $c) => (bool)preg_match('/^[A-Z]{2}$/', $c))));
        return new self(
            $storage,
            (int)$get('orderStoragePid', 0) ?: ($storage[0] ?? 0),
            $countries,
            (bool)$get('pricesIncludeTax', true),
            strtoupper((string)$get('currency', 'EUR')) ?: 'EUR',
            (string)$get('orderNumberPrefix', ''),
            (int)$get('cartPid', 0),
            (int)$get('termsPid', 0),
            (int)$get('privacyPid', 0),
            (string)$get('mail.from', ''),
            (string)$get('mail.fromName', ''),
            (string)$get('mail.shopEmail', ''),
            (string)$get('bankDetails', ''),
            self::decimal((string)$get('minimumOrderTotal', '')),
            max(0, (int)$get('lowStockThreshold', 0)),
            (bool)$get('tax.reverseCharge', false),
            strtoupper(trim((string)$get('tax.originCountry', ''))) ?: ($countries[0] ?? ''),
            (bool)$get('tax.viesCheck', true),
        );
    }

    /** "50", "50.5", "50,50" → decimal string; empty, zero or invalid → '' (no minimum) */
    private static function decimal(string $value): string
    {
        $value = str_replace(',', '.', trim($value));
        return is_numeric($value) && bccomp($value, '0', 4) > 0 ? $value : '';
    }
}
