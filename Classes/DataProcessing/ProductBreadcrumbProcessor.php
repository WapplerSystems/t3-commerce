<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\DataProcessing;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Utility\RootlineUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;
use TYPO3\CMS\Frontend\ContentObject\DataProcessorInterface;
use TYPO3\CMS\Frontend\DataProcessing\MenuProcessor;
use WapplerSystems\Commerce\Catalog\CatalogRepository;
use WapplerSystems\Commerce\Catalog\CategoryPages;
use WapplerSystems\Commerce\Product\ProductRowRepository;

/**
 * Breadcrumb of the product detail page: home › category › sub category › product, instead of home › "Product" (the
 * detail page is usually hidden in menus, so the template's breadcrumb shows nothing at all).
 *
 * Runs after the theme's breadcrumb processor and replaces its variable on detail pages only, in the same item shape
 * (MenuProcessor items: title, link, active, current, data), so the theme's breadcrumb partial renders it unchanged:
 *
 *     page.10.dataProcessing.2010 = WapplerSystems\Commerce\DataProcessing\ProductBreadcrumbProcessor
 *     page.10.dataProcessing.2010.as = breadcrumb
 *
 * The category trail is the rootline of the page that lists the product's most specific category (CategoryPages):
 * of all its categories with a page, the one whose page lies deepest in the tree. Without such a page the processor
 * leaves the breadcrumb alone.
 *
 * Options: as (variable, default "breadcrumb"), entryLevel (rootline level to start at, default 0 = site root),
 * titleField (default "nav_title // title").
 */
final class ProductBreadcrumbProcessor implements DataProcessorInterface
{
    public function __construct(
        private readonly CatalogRepository $catalog,
        private readonly CategoryPages $categoryPages,
        private readonly ConnectionPool $connectionPool,
        private readonly MenuProcessor $menuProcessor,
    ) {}

    public function process(ContentObjectRenderer $cObj, array $contentObjectConfiguration, array $processorConfiguration, array $processedData): array
    {
        $as = (string)($processorConfiguration['as'] ?? 'breadcrumb') ?: 'breadcrumb';
        $request = $cObj->getRequest();
        $arguments = $request->getAttribute('routing')?->getArguments() ?? [];
        $uid = (int)($arguments['tx_wscommerce_productdetail']['product'] ?? $request->getQueryParams()['tx_wscommerce_productdetail']['product'] ?? 0);
        $site = $request->getAttribute('site');
        if ($uid <= 0 || !$site instanceof Site) {
            return $processedData;
        }
        $product = $this->catalog->findByUid($uid);
        if ($product === null) {
            return $processedData;
        }
        $page = $this->categoryPage((int)$product['uid'], $site->getRootPageId());
        if ($page === 0) {
            return $processedData;
        }

        $entryLevel = max(0, (int)($processorConfiguration['entryLevel'] ?? 0));
        $rootline = array_reverse(GeneralUtility::makeInstance(RootlineUtility::class, $page)->get());
        $uids = array_map(static fn(array $p) => (int)$p['uid'], array_slice($rootline, $entryLevel));
        $menu = $this->menuProcessor->process($cObj, [], [
            'special' => 'list',
            'special.' => ['value' => implode(',', $uids)],
            'includeNotInMenu' => 1,
            'titleField' => (string)($processorConfiguration['titleField'] ?? 'nav_title // title'),
            'as' => 'trail',
        ], [])['trail'] ?? [];
        foreach ($menu as &$item) {
            $item['active'] = 1;
            $item['current'] = 0;
        }
        unset($item);
        $menu[] = [
            'title' => (string)$product['title'],
            'link' => (string)$request->getUri()->withQuery('')->withFragment(''),
            'target' => '',
            'active' => 1,
            'current' => 1,
            'spacer' => 0,
            'hasSubpages' => 0,
            'data' => ['uid' => $page, 'product' => (int)$product['uid']],
        ];
        $processedData[$as] = $menu;
        return $processedData;
    }

    /** The page of the product's most specific category: of its categories with a page, the deepest one. */
    private function categoryPage(int $product, int $rootPageId): int
    {
        $qb = $this->connectionPool->getQueryBuilderForTable('sys_category_record_mm');
        $categories = $qb->select('uid_local')
            ->from('sys_category_record_mm')
            ->where(
                $qb->expr()->eq('uid_foreign', $qb->createNamedParameter($product, Connection::PARAM_INT)),
                $qb->expr()->eq('tablenames', $qb->createNamedParameter(ProductRowRepository::TABLE)),
                $qb->expr()->eq('fieldname', $qb->createNamedParameter('categories')),
            )
            ->orderBy('sorting_foreign')->addOrderBy('uid_local')
            ->executeQuery()->fetchFirstColumn();
        $best = 0;
        $bestDepth = -1;
        foreach ($categories as $category) {
            $page = $this->categoryPages->pageOf((int)$category, $rootPageId);
            if ($page === 0) {
                continue;
            }
            $depth = count(GeneralUtility::makeInstance(RootlineUtility::class, $page)->get());
            if ($depth > $bestDepth) {
                $best = $page;
                $bestDepth = $depth;
            }
        }
        return $best;
    }
}
