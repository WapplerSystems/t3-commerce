<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Address;

/**
 * States and provinces of the countries whose addresses need one (US, CA): the checkout asks for it, tax rates can
 * be set per region (US sales tax). Codes are the ISO 3166-2 subdivision codes without the country prefix.
 * Other countries have no list; a region entered there is kept as text.
 */
final class Regions
{
    private const LIST = [
        'US' => [
            'AL' => 'Alabama', 'AK' => 'Alaska', 'AZ' => 'Arizona', 'AR' => 'Arkansas', 'CA' => 'California',
            'CO' => 'Colorado', 'CT' => 'Connecticut', 'DE' => 'Delaware', 'DC' => 'District of Columbia',
            'FL' => 'Florida', 'GA' => 'Georgia', 'HI' => 'Hawaii', 'ID' => 'Idaho', 'IL' => 'Illinois',
            'IN' => 'Indiana', 'IA' => 'Iowa', 'KS' => 'Kansas', 'KY' => 'Kentucky', 'LA' => 'Louisiana',
            'ME' => 'Maine', 'MD' => 'Maryland', 'MA' => 'Massachusetts', 'MI' => 'Michigan', 'MN' => 'Minnesota',
            'MS' => 'Mississippi', 'MO' => 'Missouri', 'MT' => 'Montana', 'NE' => 'Nebraska', 'NV' => 'Nevada',
            'NH' => 'New Hampshire', 'NJ' => 'New Jersey', 'NM' => 'New Mexico', 'NY' => 'New York',
            'NC' => 'North Carolina', 'ND' => 'North Dakota', 'OH' => 'Ohio', 'OK' => 'Oklahoma', 'OR' => 'Oregon',
            'PA' => 'Pennsylvania', 'RI' => 'Rhode Island', 'SC' => 'South Carolina', 'SD' => 'South Dakota',
            'TN' => 'Tennessee', 'TX' => 'Texas', 'UT' => 'Utah', 'VT' => 'Vermont', 'VA' => 'Virginia',
            'WA' => 'Washington', 'WV' => 'West Virginia', 'WI' => 'Wisconsin', 'WY' => 'Wyoming',
        ],
        'CA' => [
            'AB' => 'Alberta', 'BC' => 'British Columbia', 'MB' => 'Manitoba', 'NB' => 'New Brunswick',
            'NL' => 'Newfoundland and Labrador', 'NS' => 'Nova Scotia', 'NT' => 'Northwest Territories',
            'NU' => 'Nunavut', 'ON' => 'Ontario', 'PE' => 'Prince Edward Island', 'QC' => 'Quebec',
            'SK' => 'Saskatchewan', 'YT' => 'Yukon',
        ],
    ];

    /** Countries whose addresses need a region. @return list<string> */
    public static function countries(): array
    {
        return array_keys(self::LIST);
    }

    public static function has(string $country): bool
    {
        return isset(self::LIST[strtoupper($country)]);
    }

    /** @return array<string, string> code => name */
    public static function forCountry(string $country): array
    {
        return self::LIST[strtoupper($country)] ?? [];
    }

    /**
     * The code for "MI", "mi", "US-MI" or "Michigan" (case-insensitive) in a country with a list; else the trimmed
     * input (other countries, unknown names) – '' stays ''.
     */
    public static function normalize(string $country, string $region): string
    {
        $region = trim($region);
        $list = self::forCountry($country);
        if ($region === '' || $list === []) {
            return $region;
        }
        $upper = mb_strtoupper($region);
        $prefix = strtoupper($country) . '-';
        if (str_starts_with($upper, $prefix)) {
            $upper = substr($upper, strlen($prefix));
        }
        if (isset($list[$upper])) {
            return $upper;
        }
        foreach ($list as $code => $name) {
            if (mb_strtoupper($name) === $upper) {
                return $code;
            }
        }
        return $region;
    }

    /** Whether $region is one of the country's regions (by code or name). Countries without a list: any. */
    public static function isValid(string $country, string $region): bool
    {
        return !self::has($country) || isset(self::forCountry($country)[self::normalize($country, $region)]);
    }
}
