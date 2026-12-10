<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Checkout;

use Doctrine\DBAL\ArrayParameterType;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\LanguageAspect;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\FrontendRestrictionContainer;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Shipping or payment method records of the configuration folder(s), visible ones only, in sorting order, titles in
 * the current language (mixed overlay: an untranslated method keeps its default title).
 */
abstract class MethodRecordRepository
{
    public function __construct(
        protected readonly ConnectionPool $connectionPool,
        protected readonly Context $context,
    ) {}

    /**
     * @param list<int> $storagePids
     * @return list<array<string, mixed>>
     */
    protected function findVisible(string $table, array $storagePids): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->setRestrictions(GeneralUtility::makeInstance(FrontendRestrictionContainer::class, $this->context));
        $qb->select('*')->from($table)
            ->where($qb->expr()->in('sys_language_uid', [0, -1]))
            ->orderBy('sorting');
        if ($storagePids !== []) {
            $qb->andWhere($qb->expr()->in('pid', $qb->createNamedParameter($storagePids, ArrayParameterType::INTEGER)));
        }
        $rows = $qb->executeQuery()->fetchAllAssociative();
        $language = $this->context->getAspect('language');
        if (!$language instanceof LanguageAspect || $language->getContentId() === 0) {
            return $rows;
        }
        $mixed = new LanguageAspect($language->getId(), $language->getContentId(), LanguageAspect::OVERLAYS_MIXED, $language->getFallbackChain());
        $pageRepository = GeneralUtility::makeInstance(PageRepository::class, $this->context);
        return array_map(
            static fn(array $row) => array_replace($row, $pageRepository->getLanguageOverlay($table, $row, $mixed) ?? [], ['uid' => $row['uid']]),
            $rows
        );
    }

    /** CSV of ISO codes from a multi-select; empty = all countries */
    protected static function allowsCountry(array $row, string $country): bool
    {
        $countries = array_filter(array_map('trim', explode(',', strtoupper((string)($row['countries'] ?? '')))));
        return $countries === [] || in_array(strtoupper($country), $countries, true);
    }
}
