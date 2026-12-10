<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\ViewHelpers;

use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;

/**
 * Formats a decimal string as currency in the locale of the current site language.
 *
 *     <commerce:price amount="{price.price}" currency="CHF" />  →  CHF 1'234.50 (de-CH) / 1.234,50 € (de-DE)
 */
final class PriceViewHelper extends AbstractViewHelper
{
    public function initializeArguments(): void
    {
        $this->registerArgument('amount', 'string', 'Decimal string, e.g. "1234.50"', true);
        $this->registerArgument('currency', 'string', 'ISO 4217 code', false, 'EUR');
        $this->registerArgument('locale', 'string', 'Locale (e.g. de-CH); default: language of the current site request. Mails from the backend pass the order language.', false, '');
    }

    public function render(): string
    {
        $amount = (string)$this->arguments['amount'];
        $currency = strtoupper((string)$this->arguments['currency']);
        $request = $this->renderingContext->hasAttribute(\Psr\Http\Message\ServerRequestInterface::class)
            ? $this->renderingContext->getAttribute(\Psr\Http\Message\ServerRequestInterface::class)
            : null;
        $language = $request?->getAttribute('language');
        $locale = (string)$this->arguments['locale'] ?: ($language instanceof SiteLanguage ? (string)$language->getLocale() : 'en-US');
        $formatter = new \NumberFormatter($locale, \NumberFormatter::CURRENCY);
        $formatted = $formatter->formatCurrency((float)$amount, $currency);
        return $formatted === false ? $amount . ' ' . $currency : $formatted;
    }
}
