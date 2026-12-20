<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Warmup;

use Doctrine\DBAL\ArrayParameterType;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\FrontendRestrictionContainer;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\Product\Visibility;
use WapplerSystems\Commerce\Store\StoreScope;
use WapplerSystems\Commerce\Store\StoreSettings;

/**
 * The frontend URLs worth warming after the page cache was emptied (deploy, import, demo reset): every page an
 * anonymous visitor can open, and every product detail page – per enabled language of the site.
 *
 * Seen the way a visitor without login sees them: hidden, timed-out and group-restricted pages and products are
 * left out, and so is everything below a page the visitor cannot reach. Only standard pages are fetched (folders,
 * shortcuts, links and spacers are walked through, mount points are not). In a translation only pages and products
 * that have one are fetched – what falls back to the default language is warmed there already.
 *
 * Cart, checkout, account and the bare detail page are skipped: they depend on the visitor (or need a product), so a
 * cached copy would never be served.
 */
final class WarmupUrlCollector
{
    private const PAGES = 'pages';

    public function __construct(private readonly ConnectionPool $connectionPool) {}

    /**
     * @return list<array{url: string, language: int, type: 'page'|'product', uid: int}> uid of the page or the product
     */
    public function collect(Site $site, ?int $onlyLanguage = null, bool $withProducts = true): array
    {
        $settings = StoreSettings::of($site);
        $detailPid = (int)$settings->get('commerce.detailPid', 0);
        $skip = array_filter([
            $detailPid,
            (int)$settings->get('commerce.cartPid', 0),
            (int)$settings->get('commerce.checkoutPid', 0),
            (int)$settings->get('commerce.accountPid', 0),
        ]);
        $pages = array_values(array_diff($this->pagesOfTree($site->getRootPageId()), $skip));
        $products = $withProducts && $detailPid > 0 ? $this->products($site) : [];

        $urls = [];
        foreach ($site->getLanguages() as $language) {
            $languageId = $language->getLanguageId();
            if ($onlyLanguage !== null && $languageId !== $onlyLanguage) {
                continue;
            }
            foreach ($languageId === 0 ? $pages : $this->translated(self::PAGES, $pages, $languageId) as $page) {
                $urls[] = ['url' => $this->uri($site, $page, $language), 'language' => $languageId, 'type' => 'page', 'uid' => $page];
            }
            $languageProducts = $languageId === 0
                ? array_keys($products)
                : array_merge(
                    array_keys(array_filter($products, static fn(int $rowLanguage) => $rowLanguage === -1)),
                    $this->translated(ProductRowRepository::TABLE, array_keys(array_filter($products, static fn(int $rowLanguage) => $rowLanguage === 0)), $languageId),
                );
            foreach ($languageProducts as $product) {
                $urls[] = ['url' => $this->uri($site, $detailPid, $language, [
                    'tx_wscommerce_productdetail' => ['action' => 'show', 'controller' => 'Product', 'product' => $product],
                ]), 'language' => $languageId, 'type' => 'product', 'uid' => $product];
            }
        }
        return $urls;
    }

    /**
     * Standard pages from the root down, in tree order (siblings by sorting).
     *
     * @return list<int>
     */
    private function pagesOfTree(int $root): array
    {
        $result = [];
        $walk = function (array $rows) use (&$walk, &$result): void {
            foreach ($rows as $row) {
                $doktype = (int)$row['doktype'];
                if ($doktype === PageRepository::DOKTYPE_DEFAULT) {
                    $result[] = (int)$row['uid'];
                }
                // a mount point shows another tree under its own address – warmed where that tree lives
                if ($doktype !== PageRepository::DOKTYPE_MOUNTPOINT) {
                    $walk($this->children((int)$row['uid']));
                }
            }
        };
        $qb = $this->queryBuilder(self::PAGES);
        $walk($qb->select('uid', 'doktype')->from(self::PAGES)
            ->where($qb->expr()->eq('uid', $qb->createNamedParameter($root, Connection::PARAM_INT)))
            ->executeQuery()->fetchAllAssociative());
        return $result;
    }

    /** @return list<array{uid: int|string, doktype: int|string}> */
    private function children(int $parent): array
    {
        $qb = $this->queryBuilder(self::PAGES);
        return $qb->select('uid', 'doktype')->from(self::PAGES)
            ->where(
                $qb->expr()->eq('pid', $qb->createNamedParameter($parent, Connection::PARAM_INT)),
                $qb->expr()->eq('sys_language_uid', 0),
            )
            ->orderBy('sorting')
            ->executeQuery()->fetchAllAssociative();
    }

    /**
     * Products with a page of their own in this store: no variants (they are shown on their parent's page), not
     * "not visible individually" (parts of bundles and grouped products, whose detail page answers 404).
     *
     * @return array<int, int> uid => sys_language_uid (0, or -1 for "all languages")
     */
    private function products(Site $site): array
    {
        $qb = $this->queryBuilder(ProductRowRepository::TABLE);
        $rows = $qb->select('uid', 'sys_language_uid')->from(ProductRowRepository::TABLE)
            ->where(
                $qb->expr()->in('sys_language_uid', [0, -1]),
                $qb->expr()->eq('parent', 0),
                $qb->expr()->neq('visibility', Visibility::NOT_INDIVIDUALLY),
                StoreScope::constraint($qb, $site->getIdentifier()),
            )
            ->orderBy('sorting')
            ->executeQuery()->fetchAllAssociative();
        $result = [];
        foreach ($rows as $row) {
            $result[(int)$row['uid']] = (int)$row['sys_language_uid'];
        }
        return $result;
    }

    /**
     * Those of $uids that have a visible translation into $languageId, in the order of $uids.
     *
     * @param list<int> $uids
     * @return list<int>
     */
    private function translated(string $table, array $uids, int $languageId): array
    {
        if ($uids === []) {
            return [];
        }
        $qb = $this->queryBuilder($table);
        $found = array_flip(array_map('intval', $qb->select('l10n_parent')->from($table)
            ->where(
                $qb->expr()->eq('sys_language_uid', $qb->createNamedParameter($languageId, Connection::PARAM_INT)),
                $qb->expr()->in('l10n_parent', $qb->createNamedParameter($uids, ArrayParameterType::INTEGER)),
            )
            ->executeQuery()->fetchFirstColumn()));
        return array_values(array_filter($uids, static fn(int $uid) => isset($found[$uid])));
    }

    private function uri(Site $site, int $page, SiteLanguage $language, array $parameters = []): string
    {
        return (string)$site->getRouter()->generateUri($page, ['_language' => $language] + $parameters);
    }

    /**
     * Deleted, hidden, start/end time and frontend groups as for a visitor without login – a fresh context, not the
     * one of the running process (a CLI or backend user may see hidden records).
     */
    private function queryBuilder(string $table): QueryBuilder
    {
        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->setRestrictions(new FrontendRestrictionContainer(new Context()));
        return $qb;
    }
}
