<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Seo\XmlSitemap;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\FrontendRestrictionContainer;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;
use TYPO3\CMS\Seo\XmlSitemap\AbstractXmlSitemapDataProvider;
use WapplerSystems\Commerce\Product\ProductRowRepository;

/**
 * XML sitemap of the product detail pages (EXT:seo), see the TypoScript of the site set. One entry per visible
 * top-level product (no variants – they have no page of their own) of the configured folders, linked by its
 * default-language uid; in another language only products that have a translation (or are "all languages").
 * The URL goes through the route enhancer, so it carries the slug in the sitemap's language.
 *
 * config: pid (folder uids, CSV), recursive (levels), url.pageId (detail page)
 */
final class ProductXmlSitemapDataProvider extends AbstractXmlSitemapDataProvider
{
    public function __construct(ServerRequestInterface $request, string $key, array $config = [], ?ContentObjectRenderer $cObj = null)
    {
        parent::__construct($request, $key, $config, $cObj);
        $this->generateItems();
    }

    public function generateItems(): void
    {
        $context = GeneralUtility::makeInstance(Context::class);
        $languageId = (int)$context->getPropertyFromAspect('language', 'id', 0);
        $pids = GeneralUtility::intExplode(',', (string)($this->config['pid'] ?? ''), true);
        if ($pids !== [] && (int)($this->config['recursive'] ?? 0) > 0) {
            $pids = GeneralUtility::makeInstance(PageRepository::class)->getPageIdsRecursive($pids, (int)$this->config['recursive']);
        }
        $pool = GeneralUtility::makeInstance(ConnectionPool::class);
        $qb = $pool->getQueryBuilderForTable(ProductRowRepository::TABLE);
        $qb->setRestrictions(GeneralUtility::makeInstance(FrontendRestrictionContainer::class, $context));
        $qb->select('uid', 'tstamp', 'sys_language_uid')->from(ProductRowRepository::TABLE)
            ->where(
                $qb->expr()->in('sys_language_uid', [0, -1]),
                $qb->expr()->eq('parent', 0),
                // parts of bundles and grouped products have no page of their own (the detail page answers 404)
                $qb->expr()->neq('visibility', \WapplerSystems\Commerce\Product\Visibility::NOT_INDIVIDUALLY),
            )
            ->orderBy('sorting');
        if ($pids !== []) {
            $qb->andWhere($qb->expr()->in('pid', $pids));
        }
        $site = $this->request->getAttribute('site');
        if ($site instanceof \TYPO3\CMS\Core\Site\Entity\Site) {
            // only products sold in this site
            $qb->andWhere(\WapplerSystems\Commerce\Store\StoreScope::constraint($qb, $site->getIdentifier()));
        }
        $rows = $qb->executeQuery()->fetchAllAssociative();

        if ($languageId > 0 && $rows !== []) {
            $tq = $pool->getQueryBuilderForTable(ProductRowRepository::TABLE);
            $tq->setRestrictions(GeneralUtility::makeInstance(FrontendRestrictionContainer::class, $context));
            $translated = array_flip(array_map('intval', $tq->select('l10n_parent')->from(ProductRowRepository::TABLE)
                ->where(
                    $tq->expr()->eq('sys_language_uid', $languageId),
                    $tq->expr()->in('l10n_parent', array_map(static fn(array $row) => (int)$row['uid'], $rows)),
                )
                ->executeQuery()->fetchFirstColumn()));
            $rows = array_values(array_filter($rows, static fn(array $row) => (int)$row['sys_language_uid'] === -1 || isset($translated[(int)$row['uid']])));
        }

        if ((int)($this->config['url']['pageId'] ?? 0) <= 0) {
            return;
        }
        foreach ($rows as $row) {
            $this->items[] = ['data' => $row, 'lastMod' => (int)$row['tstamp'], 'priority' => 0.6];
        }
    }

    protected function defineUrl(array $data): array
    {
        if ((int)($this->config['url']['pageId'] ?? 0) <= 0) {
            return $data;
        }
        $data['loc'] = $this->cObj->createUrl([
            'parameter' => (int)($this->config['url']['pageId'] ?? 0),
            'additionalParams' => '&tx_wscommerce_productdetail[product]=' . (int)$data['data']['uid'],
            'forceAbsoluteUrl' => 1,
        ]);
        return $data;
    }
}
