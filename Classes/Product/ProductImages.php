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
        return array_map(static fn(array $images) => $images[0] ?? null, $this->all($rows));
    }

    /**
     * All images of many products in two queries, in their order (the variant gallery of the detail page).
     *
     * @param list<array<string, mixed>> $rows product rows (uid, optionally _LOCALIZED_UID)
     * @return array<int, list<FileReference>> product uid => images
     */
    public function all(array $rows): array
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
        $byProduct = [];
        foreach ($references as $reference) {
            $byProduct[(int)$reference['uid_foreign']][] = $reference;
        }
        if ($byProduct !== []) {
            $fileUids = array_values(array_unique(array_map(static fn(array $r) => (int)$r['uid_local'], $references)));
            $fq = $this->connectionPool->getQueryBuilderForTable('sys_file');
            $fq->getRestrictions()->removeAll();
            $files = $fq->select('*')->from('sys_file')
                ->where($fq->expr()->in('uid', $fq->createNamedParameter($fileUids, ArrayParameterType::INTEGER)))
                ->executeQuery()->fetchAllAssociative();
            foreach ($files as $file) {
                // known to the factory: the references below need no query for their file
                $this->resourceFactory->getFileObject((int)$file['uid'], $file);
            }
        }
        $result = [];
        foreach ($rows as $row) {
            // the translation's own images win over those of the default-language record
            $references = $byProduct[(int)($row['_LOCALIZED_UID'] ?? 0)] ?? $byProduct[(int)$row['uid']] ?? [];
            $images = [];
            foreach ($references as $reference) {
                try {
                    $images[] = $this->resourceFactory->getFileReferenceObject((int)$reference['uid'], $reference);
                } catch (\Throwable) {
                    // missing file: left out
                }
            }
            $result[(int)$row['uid']] = $images;
        }
        return $result;
    }
}
