<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Pricing;

use Doctrine\DBAL\ArrayParameterType;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;

/**
 * Store prices (tx_wscommerce_domain_model_siteprice): base and special price of a product in one site.
 * Cached per request; prime() loads a whole listing with one query. Two entries for the same site: the older counts.
 */
final class SitePriceRepository
{
    public const TABLE = 'tx_wscommerce_domain_model_siteprice';

    /** @var array<string, array<int, array{price: string, special_price: ?string}|null>> site => product => row */
    private array $cache = [];

    public function __construct(private readonly ConnectionPool $connectionPool) {}

    /** @return array{price: string, special_price: ?string}|null */
    public function find(int $product, string $site): ?array
    {
        if ($site === '') {
            return null;
        }
        if (!array_key_exists($product, $this->cache[$site] ?? [])) {
            $this->prime([$product], $site);
        }
        return $this->cache[$site][$product];
    }

    /** @param list<int> $products */
    public function prime(array $products, string $site): void
    {
        $missing = array_values(array_filter(array_unique($products), fn(int $p) => !array_key_exists($p, $this->cache[$site] ?? [])));
        if ($missing === [] || $site === '') {
            return;
        }
        foreach ($missing as $product) {
            $this->cache[$site][$product] = null;
        }
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $rows = $qb->select('product', 'price', 'special_price')->from(self::TABLE)
            ->where(
                $qb->expr()->in('product', $qb->createNamedParameter($missing, ArrayParameterType::INTEGER)),
                $qb->expr()->eq('site', $qb->createNamedParameter($site)),
            )
            ->orderBy('uid')
            ->executeQuery()->fetchAllAssociative();
        foreach ($rows as $row) {
            if ($this->cache[$site][(int)$row['product']] !== null) {
                continue;
            }
            $this->cache[$site][(int)$row['product']] = [
                'price' => (string)$row['price'],
                'special_price' => $row['special_price'] === null ? null : (string)$row['special_price'],
            ];
        }
    }

    public function reset(): void
    {
        $this->cache = [];
    }
}
