<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Product;

use Doctrine\DBAL\ArrayParameterType;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Resource\FileReference;
use TYPO3\CMS\Core\Resource\ResourceFactory;

/**
 * The first image of many products in two queries (references, files) instead of a few per product – for listings,
 * cards and the backend product list. The translation's own images win over those of the default-language record.
 */
final readonly class ProductImages
{
    public function __construct(
        private ConnectionPool $connectionPool,
        private ResourceFactory $resourceFactory,
    ) {}

    /**
     * @param list<array<string, mixed>> $rows product rows (uid, optionally _LOCALIZED_UID)
     * @return array<int, FileReference|null> product uid => first image
     */
    public function first(array $rows): array
    {
        $uids = [];
        foreach ($rows as $row) {
            $uids[] = (int)($row['_LOCALIZED_UID'] ?? 0);
            $uids[] = (int)$row['uid'];
        }
        $uids = array_values(array_unique(array_filter($uids)));
        if ($uids === []) {
            return [];
        }
        $qb = $this->connectionPool->getQueryBuilderForTable('sys_file_reference');
        $references = $qb->select('*')->from('sys_file_reference')
            ->where(
                $qb->expr()->in('uid_foreign', $qb->createNamedParameter($uids, ArrayParameterType::INTEGER)),
                $qb->expr()->eq('tablenames', $qb->createNamedParameter(ProductRowRepository::TABLE)),
                $qb->expr()->eq('fieldname', $qb->createNamedParameter('images')),
            )
            ->orderBy('uid_foreign')->addOrderBy('sorting_foreign')
            ->executeQuery()->fetchAllAssociative();
        $first = [];
        foreach ($references as $reference) {
            $first[(int)$reference['uid_foreign']] ??= $reference;
        }
        if ($first !== []) {
            $fq = $this->connectionPool->getQueryBuilderForTable('sys_file');
            $fq->getRestrictions()->removeAll();
            $files = $fq->select('*')->from('sys_file')
                ->where($fq->expr()->in('uid', $fq->createNamedParameter(array_values(array_unique(array_map(static fn(array $r) => (int)$r['uid_local'], $first))), ArrayParameterType::INTEGER)))
                ->executeQuery()->fetchAllAssociative();
            foreach ($files as $file) {
                // known to the factory: the references below need no query for their file
                $this->resourceFactory->getFileObject((int)$file['uid'], $file);
            }
        }
        $result = [];
        foreach ($rows as $row) {
            $reference = $first[(int)($row['_LOCALIZED_UID'] ?? 0)] ?? $first[(int)$row['uid']] ?? null;
            try {
                $result[(int)$row['uid']] = $reference !== null ? $this->resourceFactory->getFileReferenceObject((int)$reference['uid'], $reference) : null;
            } catch (\Throwable) {
                // missing file: a placeholder is shown
                $result[(int)$row['uid']] = null;
            }
        }
        return $result;
    }
}
