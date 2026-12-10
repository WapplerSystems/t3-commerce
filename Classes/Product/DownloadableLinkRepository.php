<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Product;

use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\LanguageAspect;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Resource\FileReference;
use TYPO3\CMS\Core\Resource\FileRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Download links of downloadable products. Links without price are part of the product, links with a price are
 * extras the customer chooses (Magento "links can be purchased separately"). Titles in the current language
 * (mixed overlay), price/limits from the default language (l10n_mode=exclude), files always of the default record.
 */
final class DownloadableLinkRepository
{
    public const TABLE = 'tx_wscommerce_domain_model_downloadablelink';

    /** @var array<string, list<array<string, mixed>>> */
    private array $cache = [];

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly Context $context,
        private readonly FileRepository $files,
    ) {}

    /** @return list<array<string, mixed>> link rows in sorting order, with "optional" (has a price) */
    public function findForProduct(int $product): array
    {
        $language = (int)$this->context->getPropertyFromAspect('language', 'contentId', 0);
        $key = $product . ':' . $language;
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $rows = $qb->select('*')->from(self::TABLE)
            ->where(
                $qb->expr()->eq('product', $qb->createNamedParameter($product, Connection::PARAM_INT)),
                $qb->expr()->in('sys_language_uid', [0, -1]),
            )
            ->orderBy('sorting')
            ->executeQuery()
            ->fetchAllAssociative();
        $aspect = $this->context->getAspect('language');
        if ($aspect instanceof LanguageAspect && $aspect->getContentId() > 0) {
            $mixed = new LanguageAspect($aspect->getId(), $aspect->getContentId(), LanguageAspect::OVERLAYS_MIXED, $aspect->getFallbackChain());
            $pageRepository = GeneralUtility::makeInstance(PageRepository::class, $this->context);
            $rows = array_map(
                static fn(array $row) => array_replace($row, $pageRepository->getLanguageOverlay(self::TABLE, $row, $mixed) ?? [], ['uid' => $row['uid']]),
                $rows
            );
        }
        foreach ($rows as &$row) {
            $row['optional'] = bccomp((string)$row['price'], '0', 4) > 0;
        }
        return $this->cache[$key] = $rows;
    }

    /** A link row regardless of "deleted": a bought link stays downloadable when the editor removes it later. */
    public function findByUid(int $uid): ?array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $qb->getRestrictions()->removeAll();
        $row = $qb->select('*')->from(self::TABLE)
            ->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid, Connection::PARAM_INT)))
            ->executeQuery()->fetchAssociative();
        return $row === false ? null : $row;
    }

    public function file(int $link): ?FileReference
    {
        return $this->firstReference($link, 'file');
    }

    public function sample(int $link): ?FileReference
    {
        return $this->firstReference($link, 'sample');
    }

    private function firstReference(int $link, string $field): ?FileReference
    {
        foreach ($this->files->findByRelation(self::TABLE, $field, $link) as $reference) {
            if ($reference instanceof FileReference) {
                return $reference;
            }
        }
        return null;
    }
}
