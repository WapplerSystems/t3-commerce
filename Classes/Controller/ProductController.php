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
    ) {}

    public function listAction(int $currentPage = 1): ResponseInterface
    {
        $framework = $this->configurationManager->getConfiguration(ConfigurationManagerInterface::CONFIGURATION_TYPE_FRAMEWORK);
        $query = new CatalogQuery(
            GeneralUtility::intExplode(',', (string)($framework['persistence']['storagePid'] ?? ''), true),
            GeneralUtility::intExplode(',', (string)($this->settings['categories'] ?? ''), true),
            (string)($this->settings['orderBy'] ?? CatalogQuery::ORDER_MANUAL),
            (bool)$this->request->getAttribute('site')->getSettings()->get('commerce.hideSoldOut', false),
        );
        $paginator = new CatalogPaginator($this->catalog, $query, max(1, $currentPage), max(1, (int)($this->settings['itemsPerPage'] ?? 12)));
        $this->addCacheTags([ProductRowRepository::TABLE, PriceRuleRepository::TABLE]);

        $this->view->assignMultiple([
            'products' => $this->views->cards($paginator->getPaginatedItems(), PriceContext::fromContext($this->context)),
            'paginator' => $paginator,
            'pagination' => new SlidingWindowPagination($paginator, 7),
            'currency' => $this->currency(),
        ]);
        return $this->htmlResponse();
    }

    public function showAction(int $product = 0): ResponseInterface
    {
        $row = $product > 0 ? $this->catalog->findByUid($product) : null;
        if ($row === null) {
            throw new PropagateResponseException(
                GeneralUtility::makeInstance(ErrorController::class)->pageNotFoundAction($this->request, 'Product not found'),
                1765300001
            );
        }
        $this->addCacheTags([ProductRowRepository::TABLE . '_' . (int)$row['uid'], PriceRuleRepository::TABLE]);
        $this->titleProvider->setTitle((string)$row['title']);

        $detail = $this->views->detail($row, PriceContext::fromContext($this->context), $this->siteLanguage());
        // rich results: schema.org Product with offers (cached with the page)
        $url = $this->uriBuilder->reset()->setCreateAbsoluteUri(true)->uriFor('show', ['product' => (int)$row['uid']]);
        $this->pageRenderer->addHeaderData($this->structuredData->scriptTag(
            $this->structuredData->build($detail, $url, $this->currency(), (string)$this->request->getAttribute('site')->getBase())
        ));
        $this->view->assignMultiple([
            'detail' => $detail,
            'currency' => $this->currency(),
        ]);
        return $this->htmlResponse();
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
}
