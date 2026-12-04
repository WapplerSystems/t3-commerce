<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tca;

use TYPO3\CMS\Core\Country\CountryProvider;

/**
 * itemsProcFunc for multi-select country fields (allowed countries of payment and shipping methods).
 * The core TCA type "country" is single-select only, so the list comes from the Country API instead.
 */
final readonly class CountryItems
{
    public function __construct(private CountryProvider $countryProvider) {}

    public function addItems(array &$params): void
    {
        foreach ($this->countryProvider->getAll() as $country) {
            $params['items'][] = [
                'label' => $country->getLocalizedNameLabel(),
                'value' => $country->getAlpha2IsoCode(),
                // getFlag() is an emoji; the backend icon registry has flags-<iso2> (Icons/Flags/*.webp)
                'icon' => 'flags-' . strtolower($country->getAlpha2IsoCode()),
            ];
        }
    }
}
