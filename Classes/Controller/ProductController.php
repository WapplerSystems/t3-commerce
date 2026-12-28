<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Controller;

use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Cache\CacheTag;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Http\PropagateResponseException;
use TYPO3\CMS\Core\Pagination\SlidingWindowPagination;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Configuration\ConfigurationManagerInterface;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;
use TYPO3\CMS\Frontend\Controller\ErrorController;
use WapplerSystems\Commerce\Promotion\PriceRuleRepository;
use WapplerSystems\Commerce\Catalog\CatalogPaginator;
use WapplerSystems\Commerce\Catalog\CatalogQuery;
use WapplerSystems\Commerce\Catalog\CatalogRepository;
use WapplerSystems\Commerce\Catalog\ProductViewFactory;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\Seo\ProductPageTitleProvider;

/**
 * Product listing and detail page, read directly from the database (until the Meilisearch index exists).
 * Both are cached: prices depend on the customer groups, and the TYPO3 page cache is already kept per
 * group combination. Cache tags: the table for listings, table_uid for the detail page – the DataHandler and
 * ProductValueService flush exactly these.
 */
final class ProductController extends ActionController
{
    public function __construct(
        private readonly CatalogRepository $catalog,
        private readonly ProductViewFactory $views,
        private readonly Context $context,
        private readonly ProductPageTitleProvider $titleProvider,
        private readonly \WapplerSystems\Commerce\Seo\ProductStructuredData $structuredData,
        private readonly \TYPO3\CMS\Core\Page\PageRenderer $pageRenderer,
        private readonly \WapplerSystems\Commerce\Review\ReviewRepository $reviews,
        private readonly \WapplerSystems\Commerce\Search\ProductSearch $search,
        private readonly \WapplerSystems\Commerce\Search\SearchResultCache $searchCache,
        private readonly \WapplerSystems\Commerce\Analytics\MatomoTracking $matomo,
        private readonly ?\Psr\Log\LoggerInterface $logger = null,
    ) {}

    /** Display currencies for the switcher (empty list = switched off). @return array{base: string, list: list<string>, url: string} */
    private function displayCurrencies(): array
    {
        $site = $this->request->getAttribute('site');
        $language = $this->siteLanguage();
        // the header's switcher (lib.commerce.currencySwitcher) makes the one above the catalog a duplicate
        $inCatalog = (bool)$site->getSettings()->get('commerce.catalogCurrencySwitcher', true);
        return [
            'base' => \WapplerSystems\Commerce\Currency\CurrencyService::base($site),
            'list' => $inCatalog ? \WapplerSystems\Commerce\Currency\CurrencyService::displayCurrencies($site) : [],
            'url' => rtrim((string)$language->getBase(), '/') . '/' . \WapplerSystems\Commerce\Currency\CurrencyMiddleware::PATH,
        ];
    }

    public function listAction(int $currentPage = 1): ResponseInterface
    {
        $framework = $this->configurationManager->getConfiguration(ConfigurationManagerInterface::CONFIGURATION_TYPE_FRAMEWORK);
        $query = new CatalogQuery(
            GeneralUtility::intExplode(',', (string)($framework['persistence']['storagePid'] ?? ''), true),
            GeneralUtility::intExplode(',', (string)($this->settings['categories'] ?? ''), true),
            (string)($this->settings['orderBy'] ?? CatalogQuery::ORDER_MANUAL),
            (bool)\WapplerSystems\Commerce\Store\StoreSettings::of($this->request->getAttribute('site'))->get('commerce.hideSoldOut', false),
        );
        // without pagination (teaser) there is only page 1 – no duplicate content under /page-2
        if (($this->settings['pagination'] ?? '1') === '0') {
            $currentPage = 1;
        }
        $paginator = new CatalogPaginator($this->catalog, $query, max(1, $currentPage), max(1, (int)($this->settings['itemsPerPage'] ?? 12)));
        $this->matomo->categoryView($this->request->getAttribute('site'), $this->currentPageUid());
        $this->addCacheTags([ProductRowRepository::TABLE, PriceRuleRepository::TABLE]);

        $this->view->assignMultiple([
            'products' => $this->views->cards($paginator->getPaginatedItems(), PriceContext::fromContext($this->context)),
            'paginator' => $paginator,
            'pagination' => new SlidingWindowPagination($paginator, 7),
            'currency' => $this->currency(),
            'currencies' => $this->displayCurrencies(),
        ]);
        return $this->htmlResponse();
    }

    public function showAction(int $product = 0): ResponseInterface
    {
        $row = $product > 0 ? $this->catalog->findByUid($product) : null;
        // parts sold only through a bundle / grouped product have no page of their own
        if ($row !== null && (int)($row['visibility'] ?? \WapplerSystems\Commerce\Product\Visibility::CATALOG_AND_SEARCH) === \WapplerSystems\Commerce\Product\Visibility::NOT_INDIVIDUALLY) {
            $row = null;
        }
        if ($row === null) {
            throw new PropagateResponseException(
                GeneralUtility::makeInstance(ErrorController::class)->pageNotFoundAction($this->request, 'Product not found'),
                1765300001
            );
        }
        $this->addCacheTags([ProductRowRepository::TABLE . '_' . (int)$row['uid'], PriceRuleRepository::TABLE]);
        $this->titleProvider->setTitle(trim((string)($row['meta_title'] ?? '')) ?: (string)$row['title']);
        $this->setMetaDescription($row);

        $detail = $this->views->detail($row, PriceContext::fromContext($this->context), $this->siteLanguage());
        $reviewSettings = \WapplerSystems\Commerce\Review\ReviewSettings::fromSite($this->request->getAttribute('site'));
        $reviewProduct = (int)($row['l10n_parent'] ?? 0) ?: (int)$row['uid'];
        $reviews = $reviewSettings->enabled ? $this->reviews->findApproved($reviewProduct, 20, 0, $this->siteLanguage()->getLanguageId()) : [];
        // rich results: schema.org Product with offers (cached with the page)
        $url = $this->uriBuilder->reset()->setCreateAbsoluteUri(true)->uriFor('show', ['product' => (int)$row['uid']]);
        $this->pageRenderer->addHeaderData($this->structuredData->scriptTag(
            $this->structuredData->build($detail, $url, $this->currency(), (string)$this->request->getAttribute('site')->getBase(), $reviews)
        ));
        $this->matomo->productView($this->request->getAttribute('site'), $detail, (int)$row['uid']);
        $distribution = $reviewSettings->enabled && $detail->product->ratingCount > 0 ? $this->reviews->distribution($reviewProduct) : [];
        $site = $this->request->getAttribute('site');
        $language = $this->siteLanguage();
        $this->view->assignMultiple([
            'detail' => $detail,
            'currency' => $this->currency(),
            'currencies' => $this->displayCurrencies(),
            // product alerts: back in stock (out of stock, no backorders) or lower price; the form posts to the middleware
            'alert' => [
                'type' => $detail->product->tracksStock && !$detail->product->inStock
                    ? (\WapplerSystems\Commerce\Alert\ProductAlertService::enabled($site, 'stock') ? 'stock' : '')
                    : ($detail->product->price !== null && !$detail->product->onRequest && \WapplerSystems\Commerce\Alert\ProductAlertService::enabled($site, 'price') ? 'price' : ''),
                'url' => rtrim((string)$language->getBase(), '/') . '/' . \WapplerSystems\Commerce\Alert\AlertMiddleware::PATH . 'subscribe',
            ],
            // "remember": posts to the account page (wishlistAdd)
            'wishlist' => (bool)\WapplerSystems\Commerce\Store\StoreSettings::of($site)->get('commerce.wishlist', true) && (int)($this->settings['accountPid'] ?? 0) > 0,
            'reviews' => [
                'enabled' => $reviewSettings->enabled,
                'items' => $reviews,
                'distribution' => array_map(static fn(int $stars, int $count) => [
                    'stars' => $stars, 'count' => $count, 'percent' => $detail->product->ratingCount > 0 ? (int)round($count / $detail->product->ratingCount * 100) : 0,
                ], array_keys($distribution), $distribution),
            ],
        ]);
        return $this->htmlResponse();
    }

    /**
     * Product search (plugin "ProductSearch", not in the page cache; results in SearchResultCache): text, facets,
     * sorting incl. price, pages – from the
     * Meilisearch index of the site language. Without index (switched off, unreachable) the database listing of the
     * same folders/categories is shown, without text search and facets.
     *
     * @param array<string, mixed> $f facet field => selected values
     */
    /**
     * @param array<string, mixed> $f facet field => selected values
     * @param list<int|string> $c categories chosen in the category facet
     * @param string $pmin lower price limit, $pmax upper price limit (customer's price)
     */
    public function searchAction(string $q = '', array $f = [], string $sort = '', int $page = 1, array $c = [], string $pmin = '', string $pmax = ''): ResponseInterface
    {
        $framework = $this->configurationManager->getConfiguration(ConfigurationManagerInterface::CONFIGURATION_TYPE_FRAMEWORK);
        $storage = GeneralUtility::intExplode(',', (string)($framework['persistence']['storagePid'] ?? ''), true);
        $categories = GeneralUtility::intExplode(',', (string)($this->settings['categories'] ?? ''), true);
        $site = $this->request->getAttribute('site');
        $query = \WapplerSystems\Commerce\Search\SearchQuery::fromArguments(
            $q, $f, $sort, $page, $storage, $categories,
            (bool)\WapplerSystems\Commerce\Store\StoreSettings::of($site)->get('commerce.hideSoldOut', false),
            max(1, (int)($this->settings['itemsPerPage'] ?? 12)),
            $c,
            $pmin,
            $pmax,
        );
        // browsing a category page (no search text): a category view
        if (trim($q) === '') {
            $this->matomo->categoryView($site, $this->currentPageUid());
        }
        $priceContext = PriceContext::fromContext($this->context);
        // everything the output depends on; prices: the customer groups (like the page cache)
        $cacheIdentifier = \WapplerSystems\Commerce\Search\SearchResultCache::identifier([
            $site->getIdentifier(),
            $this->siteLanguage()->getLanguageId(),
            (int)($this->request->getAttribute('currentContentObject')?->data['uid'] ?? 0),
            $this->settings,
            $storage,
            $categories,
            get_object_vars($query),
            $priceContext->customerGroups,
        ]);
        $result = null;
        $cacheable = false;
        if ($this->search->isEnabled($site)) {
            $cached = $this->searchCache->get($cacheIdentifier);
            if ($cached !== null) {
                return $this->htmlResponse($cached)->withHeader('Cache-Control', 'private, no-store');
            }
            try {
                $result = $this->search->search($site, $this->siteLanguage(), $query, $priceContext);
                $rows = $this->catalog->findByUids($result->uids);
                // only answers of the index: the database fallback below is no search result worth keeping
                $cacheable = true;
            } catch (\Throwable $e) {
                $this->logger?->error('Product search failed, database listing shown: {message}', ['message' => $e->getMessage()]);
                $result = null;
            }
        }
        if ($result === null) {
            $catalogQuery = new CatalogQuery($storage, $categories, CatalogQuery::ORDER_MANUAL, $query->inStockOnly);
            $paginator = new CatalogPaginator($this->catalog, $catalogQuery, $query->page, $query->perPage);
            $rows = [...$paginator->getPaginatedItems()];
            $result = new \WapplerSystems\Commerce\Search\SearchResult(
                array_map(static fn(array $row) => (int)$row['uid'], $rows),
                $this->catalog->count($catalogQuery),
                $query->page,
                max(1, (int)$paginator->getNumberOfPages()),
                [],
                false,
            );
        }
        $this->view->assignMultiple([
            'cards' => $this->views->cards($rows, $priceContext),
            'result' => $result,
            'query' => $query,
            'sorts' => \WapplerSystems\Commerce\Search\SearchQuery::SORTS,
            'suggestUrl' => \WapplerSystems\Commerce\Search\SuggestResponder::path($site) . '?language=' . $this->siteLanguage()->getLanguageId(),
            'priceRange' => $result->priceRange !== null ? ['min' => (int)floor($result->priceRange['min']), 'max' => (int)ceil($result->priceRange['max'])] : null,
            'pages' => range(1, min($result->pages, 500)),
            'activeFilters' => $this->activeFilters($query, $result),
            // unique form id: the sort select outside the form joins it with form="…"
            'formId' => 'wsc-search-form-' . (int)($this->request->getAttribute('currentContentObject')?->data['uid'] ?? 0),
            'currency' => $this->currency(),
            'currencies' => $this->displayCurrencies(),
        ]);
        if (!$cacheable) {
            return $this->htmlResponse()->withHeader('Cache-Control', 'private, no-store');
        }
        $assetsBefore = $this->searchCache->assetSnapshot();
        $html = $this->view->render();
        $this->searchCache->set($cacheIdentifier, $html, $assetsBefore);
        return $this->htmlResponse($html)->withHeader('Cache-Control', 'private, no-store');
    }

    /**
     * The visitor's selection as removable entries (Magento: "Now shopping by"): every ticked value, category and the
     * price range, each with the search arguments without it.
     *
     * @return list<array{label: string, value: string, arguments: array<string, mixed>}>
     */
    private function activeFilters(\WapplerSystems\Commerce\Search\SearchQuery $query, \WapplerSystems\Commerce\Search\SearchResult $result): array
    {
        $arguments = static fn(array $filters, array $categories, string $min, string $max): array => array_filter(
            ['q' => $query->text, 'sort' => $query->sort, 'f' => $filters, 'c' => $categories, 'pmin' => $min, 'pmax' => $max],
            static fn($value) => $value !== '' && $value !== []
        );
        $active = [];
        foreach ($result->facets as $facet) {
            foreach ($facet['values'] as $value) {
                if (!$value['selected']) {
                    continue;
                }
                $filters = $query->filters;
                $filters[$facet['field']] = array_values(array_diff($filters[$facet['field']] ?? [], [$value['value']]));
                $active[] = [
                    'label' => $facet['label'],
                    'value' => $value['label'],
                    'arguments' => $arguments(array_filter($filters), $query->categoryFilter, $query->priceMin, $query->priceMax),
                ];
            }
        }
        foreach ($result->categories as $category) {
            if ($category['selected']) {
                $active[] = [
                    'label' => \TYPO3\CMS\Extbase\Utility\LocalizationUtility::translate('search.categories', 'WsCommerce') ?? '',
                    'value' => $category['label'],
                    'arguments' => $arguments($query->filters, array_values(array_diff($query->categoryFilter, [$category['value']])), $query->priceMin, $query->priceMax),
                ];
            }
        }
        if ($query->priceMin !== '' || $query->priceMax !== '') {
            $active[] = [
                'label' => \TYPO3\CMS\Extbase\Utility\LocalizationUtility::translate('search.price', 'WsCommerce', [$this->currency()]) ?? '',
                'value' => ($query->priceMin !== '' ? $query->priceMin : '0') . ' – ' . ($query->priceMax !== '' ? $query->priceMax : '…'),
                'arguments' => $arguments($query->filters, $query->categoryFilter, '', ''),
            ];
        }
        return $active;
    }

    /** @param list<string> $tags */
    private function addCacheTags(array $tags): void
    {
        $collector = $this->request->getAttribute('frontend.cache.collector');
        foreach ($tags as $tag) {
            $collector?->addCacheTags(new CacheTag($tag));
        }
    }

    private function currency(): string
    {
        return (string)($this->settings['currency'] ?? '') ?: 'EUR';
    }

    private function siteLanguage(): SiteLanguage
    {
        return $this->request->getAttribute('language');
    }

    /** Meta and Open Graph description: the SEO field, else the start of the short description or description. */
    private function setMetaDescription(array $row): void
    {
        $text = trim((string)($row['meta_description'] ?? ''));
        if ($text === '') {
            $plain = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string)(($row['short_description'] ?? '') ?: ($row['description'] ?? ''))), ENT_QUOTES | ENT_HTML5)));
            $text = mb_strlen($plain) > 160 ? rtrim(mb_substr($plain, 0, 157)) . '…' : $plain;
        }
        if ($text === '') {
            return;
        }
        $registry = GeneralUtility::makeInstance(\TYPO3\CMS\Core\MetaTag\MetaTagManagerRegistry::class);
        $registry->getManagerForProperty('description')->addProperty('description', $text, [], true);
        $registry->getManagerForProperty('og:description')->addProperty('og:description', $text, [], true);
    }

    private function currentPageUid(): int
    {
        return (int)($this->request->getAttribute('routing')?->getPageId() ?? 0);
    }
}
