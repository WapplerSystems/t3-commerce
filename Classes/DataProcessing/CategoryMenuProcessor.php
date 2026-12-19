<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\DataProcessing;

use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;
use TYPO3\CMS\Frontend\ContentObject\DataProcessorInterface;
use WapplerSystems\Commerce\Catalog\CatalogQuery;
use WapplerSystems\Commerce\Catalog\CatalogRepository;
use WapplerSystems\Commerce\Catalog\CategoryPages;

/**
 * Products for a mega menu: adds to the items of an existing page menu (MenuProcessor output, e.g. the theme's main
 * menu) whose page lists a category the key "commerce" – the category, its product count and the first products with
 * their detail links. The template decides what to show; a page without a category gets nothing.
 *
 *     page.10.dataProcessing.2011 = WapplerSystems\Commerce\DataProcessing\CategoryMenuProcessor
 *     page.10.dataProcessing.2011 {
 *       menu = mainMenu
 *       products = 4
 *       levels = 2
 *     }
 *
 * item.commerce = {category: 12, count: 7, products: [{uid, title, link}, …]}
 *
 * Products in their backend order, only those visible in the current site and language (CatalogRepository); links
 * point to commerce.detailPid of the site. Runs after the menu processor it reads; the page cache keeps the result.
 */
final class CategoryMenuProcessor implements DataProcessorInterface
{
    public function __construct(
        private readonly CatalogRepository $catalog,
        private readonly CategoryPages $categoryPages,
    ) {}

    public function process(ContentObjectRenderer $cObj, array $contentObjectConfiguration, array $processorConfiguration, array $processedData): array
    {
        $variable = (string)($processorConfiguration['menu'] ?? 'mainMenu') ?: 'mainMenu';
        $request = $cObj->getRequest();
        $site = $request->getAttribute('site');
        $language = $request->getAttribute('language');
        if (!is_array($processedData[$variable] ?? null) || !$site instanceof Site || !$language instanceof SiteLanguage) {
            return $processedData;
        }
        $limit = max(0, (int)($processorConfiguration['products'] ?? 4));
        $levels = max(1, (int)($processorConfiguration['levels'] ?? 2));
        $detailPid = (int)$site->getSettings()->get('commerce.detailPid', 0);
        $processedData[$variable] = $this->enrich($processedData[$variable], 1, $levels, $limit, $site, $language, $detailPid);
        return $processedData;
    }

    private function enrich(array $items, int $level, int $levels, int $limit, Site $site, SiteLanguage $language, int $detailPid): array
    {
        foreach ($items as &$item) {
            $category = $this->categoryPages->categoryOf((int)($item['data']['uid'] ?? 0));
            if ($category > 0) {
                $query = new CatalogQuery([], [$category]);
                $products = [];
                foreach ($limit > 0 ? $this->catalog->find($query, $limit) : [] as $row) {
                    $products[] = ['uid' => (int)$row['uid'], 'title' => (string)$row['title'], 'link' => $this->link($site, $language, $detailPid, (int)$row['uid'])];
                }
                $item['commerce'] = ['category' => $category, 'count' => $this->catalog->count($query), 'products' => $products];
            }
            if ($level < $levels && is_array($item['children'] ?? null)) {
                $item['children'] = $this->enrich($item['children'], $level + 1, $levels, $limit, $site, $language, $detailPid);
            }
        }
        return $items;
    }

    private function link(Site $site, SiteLanguage $language, int $detailPid, int $product): string
    {
        if ($detailPid <= 0) {
            return '';
        }
        try {
            return (string)$site->getRouter()->generateUri($detailPid, ['_language' => $language,
                'tx_wscommerce_productdetail' => ['action' => 'show', 'controller' => 'Product', 'product' => $product]]);
        } catch (\Throwable) {
            return '';
        }
    }
}
