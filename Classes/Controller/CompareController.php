<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Controller;

use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;
use WapplerSystems\Commerce\Attribute\AttributeDefinitionRepository;
use WapplerSystems\Commerce\Catalog\AttributePresenter;
use WapplerSystems\Commerce\Catalog\CatalogRepository;
use WapplerSystems\Commerce\Catalog\ProductViewFactory;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Store\StoreSettings;
use WapplerSystems\Commerce\Value\ValueRepository;

/**
 * Plugin "ProductCompare" (content element, not cached): products side by side with their comparable attributes
 * (attribute flag "comparable"), price and availability – Magento's compare list.
 *
 * The list lives in a cookie of the visitor (product uids, at most 4) – no server state, no login. "Compare" on a
 * product page posts to this page (action in the POST body, no cHash); remove and clear post here as well.
 */
final class CompareController extends ActionController
{
    public const COOKIE = 'wsc_compare';
    public const MAX = 4;

    public function __construct(
        private readonly CatalogRepository $catalog,
        private readonly ProductViewFactory $views,
        private readonly ValueRepository $values,
        private readonly AttributePresenter $presenter,
        private readonly ConnectionPool $connectionPool,
        private readonly Context $context,
    ) {}

    public function showAction(): ResponseInterface
    {
        $uids = $this->uids();
        $rows = $uids !== [] ? array_column($this->catalog->findByUids($uids), null, 'uid') : [];
        // keep the visitor's order; products that are gone drop out
        $rows = array_values(array_filter(array_map(static fn(int $uid) => $rows[$uid] ?? null, $uids)));
        $cards = $rows !== [] ? $this->views->cards($rows, PriceContext::fromContext($this->context)) : [];
        $language = $this->siteLanguage();
        $languageId = $language->getLanguageId();
        $values = $rows !== [] ? $this->values->findForProducts(array_map(static fn(array $r) => (int)$r['uid'], $rows), $languageId) : [];
        $attributes = [];
        foreach ($this->comparableAttributes() as $attribute) {
            $cells = [];
            $any = false;
            foreach ($rows as $row) {
                $view = $this->presenter->presentOne($attribute, $values[(int)$row['uid']][$attribute] ?? null, $language);
                $cells[] = $view;
                $any = $any || $view !== null;
            }
            if ($any) {
                $attributes[] = ['label' => $this->presenter->label($attribute), 'cells' => $cells, 'differs' => count(array_unique(array_map(static fn($v) => $v?->text ?? '', $cells))) > 1];
            }
        }
        $this->view->assignMultiple([
            'cards' => $cards,
            'attributes' => $attributes,
            'hasShortDescription' => array_filter($cards, static fn($card) => $card->shortDescription !== '') !== [],
            'max' => self::MAX,
            'currency' => (string)StoreSettings::of($this->site())->get('commerce.currency', 'EUR'),
            'settings' => $this->settings,
        ]);
        return $this->htmlResponse()->withHeader('Cache-Control', 'private, no-store');
    }

    public function addAction(int $product = 0): ResponseInterface
    {
        $uids = $this->uids();
        if ($this->request->getMethod() === 'POST' && $product > 0 && !in_array($product, $uids, true) && $this->catalog->findByUid($product) !== null) {
            $uids[] = $product;
            if (count($uids) > self::MAX) {
                // the oldest makes room
                array_shift($uids);
                $this->addFlashMessage(\TYPO3\CMS\Extbase\Utility\LocalizationUtility::translate('compare.full', 'WsCommerce', [self::MAX]) ?? '');
            }
        }
        return $this->store($uids);
    }

    public function removeAction(int $product = 0): ResponseInterface
    {
        $uids = $this->uids();
        if ($this->request->getMethod() === 'POST') {
            $uids = array_values(array_diff($uids, [$product]));
        }
        return $this->store($uids);
    }

    public function clearAction(): ResponseInterface
    {
        return $this->store($this->request->getMethod() === 'POST' ? [] : $this->uids());
    }

    /** Saves the list in the cookie and shows the page again (POST → redirect → GET). */
    private function store(array $uids): ResponseInterface
    {
        $response = $this->redirect('show');
        $normalized = $this->request->getAttribute('normalizedParams');
        $secure = $normalized instanceof NormalizedParams && $normalized->isHttps();
        $path = rtrim($this->site()->getBase()->getPath(), '/') . '/';
        $cookie = $uids === []
            ? sprintf('%s=; Path=%s; Max-Age=0; SameSite=Lax; HttpOnly%s', self::COOKIE, $path, $secure ? '; Secure' : '')
            : sprintf('%s=%s; Path=%s; Max-Age=%d; SameSite=Lax; HttpOnly%s', self::COOKIE, implode('-', $uids), $path, 30 * 86400, $secure ? '; Secure' : '');
        return $response->withAddedHeader('Set-Cookie', $cookie);
    }

    /** @return list<int> */
    private function uids(): array
    {
        $raw = (string)($this->request->getCookieParams()[self::COOKIE] ?? '');
        $uids = preg_match('/^\d+(-\d+){0,' . (self::MAX - 1) . '}$/', $raw) ? array_map('intval', explode('-', $raw)) : [];
        return array_values(array_unique(array_filter($uids, static fn(int $u) => $u > 0)));
    }

    /** Attribute uids with the flag "comparable", in backend order. @return list<int> */
    private function comparableAttributes(): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(AttributeDefinitionRepository::TABLE);
        return array_map('intval', $qb->select('uid')->from(AttributeDefinitionRepository::TABLE)->where(
            $qb->expr()->eq('is_comparable', 1),
            $qb->expr()->eq('sys_language_uid', 0),
        )->orderBy('sorting')->addOrderBy('uid')->executeQuery()->fetchFirstColumn());
    }

    private function site(): Site
    {
        return $this->request->getAttribute('site');
    }

    private function siteLanguage(): SiteLanguage
    {
        $language = $this->request->getAttribute('language');
        return $language instanceof SiteLanguage ? $language : $this->site()->getDefaultLanguage();
    }
}
