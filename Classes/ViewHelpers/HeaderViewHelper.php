<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\ViewHelpers;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;
use WapplerSystems\Commerce\Cart\CartSummaryResponder;
use WapplerSystems\Commerce\Store\StoreSettings;

/**
 * Everything the header components need from the site, so a template passes nothing:
 * {commerce:header()} → summaryUrl, cartUrl, accountUrl, wishlistUrl ('' when off), searchUrl, suggestUrl ('' without
 * Meilisearch), currencies {base, list, url} (display currencies, empty list = off), checkoutUrl, compareUrl, drawer
 * (mini cart as drawer), css (bool).
 *
 * Only data that is the same for every visitor: the page stays cacheable. Count, subtotal and login state come
 * from the summary endpoint (cart-sync.js).
 */
final class HeaderViewHelper extends AbstractViewHelper
{
    /** @return array{summaryUrl: string, cartUrl: string, accountUrl: string, wishlistUrl: string, searchUrl: string, suggestUrl: string, currencies: array{base: string, list: list<string>, url: string}, checkoutUrl: string, compareUrl: string, drawer: bool, css: bool} */
    public function render(): array
    {
        $empty = ['summaryUrl' => '', 'cartUrl' => '', 'accountUrl' => '', 'wishlistUrl' => '', 'searchUrl' => '', 'suggestUrl' => '', 'currencies' => ['base' => '', 'list' => [], 'url' => ''], 'checkoutUrl' => '', 'compareUrl' => '', 'drawer' => false, 'css' => true];
        $request = $this->renderingContext->hasAttribute(ServerRequestInterface::class)
            ? $this->renderingContext->getAttribute(ServerRequestInterface::class)
            : ($GLOBALS['TYPO3_REQUEST'] ?? null);
        $site = $request?->getAttribute('site');
        $language = $request?->getAttribute('language');
        if (!$site instanceof Site || !$language instanceof SiteLanguage) {
            return $empty;
        }
        $settings = StoreSettings::of($site, $language->getLanguageId());
        $accountPid = (int)$settings->get('commerce.accountPid', 0);
        $accountUrl = $this->pageUrl($site, $language, $accountPid);
        return [
            'summaryUrl' => CartSummaryResponder::path($site) . '?language=' . $language->getLanguageId(),
            'cartUrl' => $this->pageUrl($site, $language, (int)$settings->get('commerce.cartPid', 0)),
            'accountUrl' => $accountUrl,
            'wishlistUrl' => $accountUrl !== '' && (bool)$settings->get('commerce.wishlist', true)
                ? $this->pageUrl($site, $language, $accountPid, ['tx_wscommerce_account' => ['action' => 'wishlist', 'controller' => 'Account']])
                : '',
            'searchUrl' => $this->pageUrl($site, $language, (int)$settings->get('commerce.searchPid', 0)),
            'suggestUrl' => (bool)$settings->get('commerce.search.enabled', false)
                ? \WapplerSystems\Commerce\Search\SuggestResponder::path($site) . '?language=' . $language->getLanguageId()
                : '',
            'currencies' => [
                'base' => \WapplerSystems\Commerce\Currency\CurrencyService::base($site),
                'list' => \WapplerSystems\Commerce\Currency\CurrencyService::displayCurrencies($site),
                'url' => rtrim((string)$language->getBase(), '/') . '/' . \WapplerSystems\Commerce\Currency\CurrencyMiddleware::PATH,
            ],
            'checkoutUrl' => $this->pageUrl($site, $language, (int)$settings->get('commerce.checkoutPid', 0)),
            'compareUrl' => $this->pageUrl($site, $language, (int)$settings->get('commerce.comparePid', 0)),
            'drawer' => (bool)$settings->get('commerce.miniCart.drawer', false),
            'css' => (bool)$settings->get('commerce.header.css', true),
        ];
    }

    /** @param array<string, mixed> $parameters */
    private function pageUrl(Site $site, SiteLanguage $language, int $pid, array $parameters = []): string
    {
        if ($pid <= 0) {
            return '';
        }
        try {
            return (string)$site->getRouter()->generateUri($pid, ['_language' => $language] + $parameters);
        } catch (\Throwable) {
            // page missing or not in this site: the element is left out instead of breaking the page
            return '';
        }
    }
}
