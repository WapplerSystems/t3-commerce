<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Api\Endpoint;

use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Database\ConnectionPool;
use WapplerSystems\Commerce\Api\ApiException;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\Search\SearchIndexQueue;

/**
 * What every catalog write of the API needs: products by SKU (default language), the item list of a batch request
 * and the follow-ups after a change – the products' cached pages are flushed and the search index is updated
 * (asynchronously when the shop messages are routed to a queue).
 */
final readonly class CatalogWriter
{
    public const MAX_ITEMS = 1000;

    public function __construct(
        private ConnectionPool $connectionPool,
        private CacheManager $cacheManager,
        private SearchIndexQueue $searchQueue,
    ) {}

    /** @return array<string, array<string, mixed>> SKU (upper case) => product row */
    public function productsBySku(array $skus): array
    {
        $skus = array_values(array_unique(array_filter(array_map(static fn($s) => is_scalar($s) ? trim((string)$s) : '', $skus))));
        if ($skus === []) {
            return [];
        }
        $qb = $this->connectionPool->getQueryBuilderForTable(ProductRowRepository::TABLE);
        $qb->getRestrictions()->removeAll()->add(new \TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction());
        $rows = $qb->select('*')->from(ProductRowRepository::TABLE)
            ->where(
                $qb->expr()->in('sku', $qb->createNamedParameter($skus, \Doctrine\DBAL\ArrayParameterType::STRING)),
                $qb->expr()->in('sys_language_uid', [0, -1]),
            )
            ->executeQuery()->fetchAllAssociative();
        $result = [];
        foreach ($rows as $row) {
            $result[strtoupper((string)$row['sku'])] ??= $row;
        }
        return $result;
    }

    /**
     * The items of a batch body: {"items": [...]} or the list itself.
     *
     * @return list<array<string, mixed>>
     * @throws ApiException 400 / 413
     */
    public static function items(array $body): array
    {
        $items = array_is_list($body) ? $body : ($body['items'] ?? null);
        if (!is_array($items) || $items === [] || !array_is_list($items)) {
            throw new ApiException(400, 'Bad request', 'Send {"items": [...]} or a list of items.');
        }
        if (count($items) > self::MAX_ITEMS) {
            throw new ApiException(413, 'Too many items', sprintf('At most %d items per request.', self::MAX_ITEMS));
        }
        return array_values(array_map(static fn($item) => is_array($item) ? $item : [], $items));
    }

    /** @param list<int> $products */
    public function changed(array $products): void
    {
        $products = array_values(array_unique($products));
        if ($products === []) {
            return;
        }
        $tags = array_map(static fn(int $uid) => ProductRowRepository::TABLE . '_' . $uid, $products);
        $this->cacheManager->flushCachesInGroupByTags('pages', [...$tags, ProductRowRepository::TABLE]);
        $this->searchQueue->products($products);
    }
}
