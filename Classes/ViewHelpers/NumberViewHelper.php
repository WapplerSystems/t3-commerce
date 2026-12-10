<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\ViewHelpers;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;

/**
 * Decimal string in the locale of the current site language, without trailing zeros: "10.5000" → 10,5 (de).
 *
 *     <commerce:number value="{option.price}" />
 */
final class NumberViewHelper extends AbstractViewHelper
{
    public function initializeArguments(): void
    {
        $this->registerArgument('value', 'string', 'Decimal string', true);
        $this->registerArgument('maxDecimals', 'int', 'At most this many decimals', false, 4);
        $this->registerArgument('locale', 'string', 'Locale; default: language of the current site request', false, '');
    }

    public function render(): string
    {
        $value = (string)$this->arguments['value'];
        $request = $this->renderingContext->hasAttribute(ServerRequestInterface::class)
            ? $this->renderingContext->getAttribute(ServerRequestInterface::class)
            : null;
        $language = $request?->getAttribute('language');
        $locale = (string)$this->arguments['locale'] ?: ($language instanceof SiteLanguage ? (string)$language->getLocale() : 'en-US');
        $formatter = new \NumberFormatter($locale, \NumberFormatter::DECIMAL);
        $formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, (int)$this->arguments['maxDecimals']);
        $formatted = is_numeric($value) ? $formatter->format((float)$value) : false;
        return $formatted === false ? $value : $formatted;
    }
}
