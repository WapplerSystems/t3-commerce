<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Catalog;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Which page shows a category: the page with a product list or product search whose plugin is limited to exactly this
 * one category. There is no separate "category page" field – the editor already made that decision by placing the
 * plugin, and a second field would drift from it. Breadcrumb and mega menu read the relation from here.
 *
 * Plugins with several categories are a fallback for categories that have no page of their own; plugins without
 * categories (the search page) do not count. Only visible, default-language content on visible pages.
 */
final class CategoryPages
{
    private const CTYPES = ['wscommerce_productlist', 'wscommerce_productsearch'];

    /** @var array{exact: array<int, list<int>>, shared: array<int, list<int>>, byPage: array<int, int>}|null */
    private ?array $map = null;

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly SiteFinder $siteFinder,
    ) {}

    /**
     * The page of a category, in the given site if one is given (several sites may list the same category); 0: none.
     */
    public function pageOf(int $category, int $rootPageId = 0): int
    {
        $map = $this->load();
        foreach ([$map['exact'][$category] ?? [], $map['shared'][$category] ?? []] as $pages) {
            foreach ($pages as $page) {
                if ($rootPageId === 0 || $this->rootOf($page) === $rootPageId) {
                    return $page;
                }
            }
        }
        return 0;
    }

    /** The category a page is dedicated to (a plugin with exactly this one category); 0: none. */
    public function categoryOf(int $page): int
    {
        return $this->load()['byPage'][$page] ?? 0;
    }

    private function rootOf(int $page): int
    {
        try {
            return $this->siteFinder->getSiteByPageId($page)->getRootPageId();
        } catch (SiteNotFoundException) {
            return 0;
        }
    }

    /** @return array{exact: array<int, list<int>>, shared: array<int, list<int>>, byPage: array<int, int>} */
    private function load(): array
    {
        if ($this->map !== null) {
            return $this->map;
        }
        $qb = $this->connectionPool->getQueryBuilderForTable('tt_content');
        $qb->getRestrictions()->removeAll();
        $rows = $qb->select('c.pid', 'c.pi_flexform')
            ->from('tt_content', 'c')
            ->join('c', 'pages', 'p', 'p.uid = c.pid')
            ->where(
                $qb->expr()->in('c.CType', $qb->createNamedParameter(self::CTYPES, Connection::PARAM_STR_ARRAY)),
                $qb->expr()->eq('c.sys_language_uid', 0),
                $qb->expr()->eq('c.deleted', 0),
                $qb->expr()->eq('c.hidden', 0),
                $qb->expr()->eq('p.deleted', 0),
                $qb->expr()->eq('p.hidden', 0),
            )
            ->orderBy('p.sorting')->addOrderBy('c.sorting')
            ->executeQuery()->fetchAllAssociative();

        $map = ['exact' => [], 'shared' => [], 'byPage' => []];
        foreach ($rows as $row) {
            $flexform = GeneralUtility::xml2array((string)$row['pi_flexform']);
            $value = is_array($flexform) ? (string)($flexform['data']['sDEF']['lDEF']['settings.categories']['vDEF'] ?? '') : '';
            $categories = array_values(array_filter(array_map(intval(...), explode(',', $value)), static fn(int $c) => $c > 0));
            $page = (int)$row['pid'];
            if (count($categories) === 1) {
                $map['exact'][$categories[0]][] = $page;
                $map['byPage'][$page] ??= $categories[0];
            } else {
                foreach ($categories as $category) {
                    $map['shared'][$category][] = $page;
                }
            }
        }
        return $this->map = $map;
    }
}
