<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Search;

use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\LanguageAspect;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/** Titles of categories (sys_category) in a site language, for the category facet and the search suggestions. */
final readonly class CategoryLabels
{
    public function __construct(
        private ConnectionPool $connectionPool,
        private Context $context,
    ) {}

    /**
     * @param list<int> $uids
     * @return array<int, string> uid => title (hidden and deleted categories are left out)
     */
    public function titles(array $uids, SiteLanguage $language): array
    {
        $uids = array_values(array_filter(array_map('intval', $uids)));
        if ($uids === []) {
            return [];
        }
        $qb = $this->connectionPool->getQueryBuilderForTable('sys_category');
        $rows = $qb->select('*')->from('sys_category')
            ->where(
                $qb->expr()->in('uid', $qb->createNamedParameter($uids, Connection::PARAM_INT_ARRAY)),
                $qb->expr()->in('sys_language_uid', [0, -1]),
            )
            ->executeQuery()->fetchAllAssociative();
        if ($language->getLanguageId() > 0) {
            $aspect = new LanguageAspect($language->getLanguageId(), $language->getLanguageId(), LanguageAspect::OVERLAYS_MIXED, $language->getFallbackLanguageIds());
            $pageRepository = GeneralUtility::makeInstance(PageRepository::class, $this->context);
            $rows = array_map(static fn(array $row) => array_replace($row, $pageRepository->getLanguageOverlay('sys_category', $row, $aspect) ?? [], ['uid' => $row['uid']]), $rows);
        }
        $result = [];
        foreach ($rows as $row) {
            $result[(int)$row['uid']] = (string)$row['title'];
        }
        return $result;
    }
}
