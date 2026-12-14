<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Currency;

use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteSettings;
use WapplerSystems\Commerce\Currency\CurrencyService;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;

/** Display currencies: ECB rates per 1 EUR, cross rates for other store currencies, manual rates win. */
final class CurrencyServiceTest extends CommerceTestCase
{
    private const NOW = 1700000123;

    private CurrencyService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new CurrencyService($this->getConnectionPool(), $this->get(RequestFactory::class), new NullLogger());
        self::assertSame(3, $this->service->store(['CHF' => '0.9400', 'USD' => '1.0500', 'GBP' => '0.8300'], self::NOW), 'store ECB rates (per 1 EUR)');
    }

    /** The site "main" with other commerce settings. */
    private function siteWith(array $commerce = []): Site
    {
        $site = $this->site();
        if ($commerce === []) {
            return $site;
        }
        $settings = $site->getSettings()->getAll();
        $settings['commerce'] = $commerce + $settings['commerce'];
        return new Site($site->getIdentifier(), $site->getRootPageId(), $site->getConfiguration(), SiteSettings::createFromSettingsTree($settings));
    }

    #[Test]
    public function displayCurrenciesAreValidCodesWithoutTheStoreCurrency(): void
    {
        self::assertSame(['EUR', 'USD'], CurrencyService::displayCurrencies($this->siteWith(['currency' => 'CHF', 'displayCurrencies' => 'EUR, usd, CHF, xx'])));
        self::assertSame([], CurrencyService::displayCurrencies($this->siteWith(['displayCurrencies' => ''])), 'off: no display currencies');
    }

    #[Test]
    public function crossRatesForAStoreInFrancs(): void
    {
        $rates = $this->service->rates($this->siteWith(['currency' => 'CHF', 'displayCurrencies' => 'EUR, usd, CHF, xx', 'currencyRates' => '']));
        self::assertSame(['CHF', ['EUR' => '1.06382978', 'USD' => '1.11702127'], self::NOW], [$rates['base'], $rates['rates'], $rates['updated']], 'EUR = 1/0.94, USD = 1.05/0.94');
    }

    #[Test]
    public function manualRateWinsInvalidEntriesIgnored(): void
    {
        $rates = $this->service->rates($this->siteWith(['currency' => 'CHF', 'displayCurrencies' => 'EUR,USD', 'currencyRates' => 'USD=1,20; foo=bar']));
        self::assertSame(['EUR' => '1.06382978', 'USD' => '1.20000000'], $rates['rates'], 'comma as decimal sign');
    }

    #[Test]
    public function euroStoreTakesEcbRatesDirectly(): void
    {
        $rates = $this->service->rates($this->siteWith(['currency' => 'EUR', 'displayCurrencies' => 'GBP,JPY', 'currencyRates' => '']));
        self::assertSame(['GBP' => '0.83000000'], $rates['rates'], 'JPY without rate left out');
    }
}
