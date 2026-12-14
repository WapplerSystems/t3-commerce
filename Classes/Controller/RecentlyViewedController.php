<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Controller;

use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;
use WapplerSystems\Commerce\Catalog\CatalogRepository;
use WapplerSystems\Commerce\Catalog\ProductViewFactory;
use WapplerSystems\Commerce\Pricing\PriceContext;

/**
 * Plugin "RecentlyViewed" (content element, not cached): the products this visitor looked at last, newest first –
 * Magento's "recently viewed products". The list lives in a cookie of the visitor (product uids), written by
 * recently-viewed.js on the product page; the page itself stays cached for everybody. Only with the site setting
 * commerce.recentlyViewed – it stores something on the visitor's device. The product of the current detail page is
 * left out.
 */
final class RecentlyViewedController extends ActionController
{
    public const COOKIE = 'wsc_recent';
    public const MAX = 12;

    public function __construct(
        private readonly CatalogRepository $catalog,
        private readonly ProductViewFactory $views,
        private readonly Context $context,
    ) {}

    public function showAction(): ResponseInterface
    {
        $enabled = (bool)$this->request->getAttribute('site')?->getSettings()->get('commerce.recentlyViewed', false);
        $uids = $enabled ? self::parse((string)($this->request->getCookieParams()[self::COOKIE] ?? '')) : [];
        $current = (int)($this->request->getQueryParams()['tx_wscommerce_productdetail']['product'] ?? 0);
        $uids = array_values(array_filter($uids, static fn(int $uid) => $uid !== $current));
        $limit = max(1, min(self::MAX, (int)($this->settings['limit'] ?? 0) ?: 4));
        $rows = $uids !== [] ? array_column($this->catalog->findByUids($uids), null, 'uid') : [];
        // the visitor's order; products that are gone (or not sold in this store) drop out
        $rows = array_slice(array_values(array_filter(array_map(static fn(int $uid) => $rows[$uid] ?? null, $uids))), 0, $limit);
        $this->view->assignMultiple([
            'cards' => $rows !== [] ? $this->views->cards($rows, PriceContext::fromContext($this->context)) : [],
            'currency' => (string)($this->settings['currency'] ?? '') ?: 'EUR',
        ]);
        return $this->htmlResponse();
    }

    /** @return list<int> newest first, unique, at most MAX */
    public static function parse(string $raw): array
    {
        if (preg_match('/^\d{1,10}(-\d{1,10}){0,' . (self::MAX - 1) . '}$/', $raw) !== 1) {
            return [];
        }
        return array_slice(array_values(array_unique(array_filter(array_map('intval', explode('-', $raw)), static fn(int $u) => $u > 0))), 0, self::MAX);
    }
}
