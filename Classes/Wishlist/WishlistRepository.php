<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Wishlist;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

/** Rows of tx_wscommerce_wishlist_item: products a customer remembered, per store. */
final readonly class WishlistRepository
{
    public const TABLE = 'tx_wscommerce_wishlist_item';
    /** a wishlist is a list, not a warehouse */
    public const MAX_ITEMS = 200;

    public function __construct(private ConnectionPool $connectionPool) {}

    /** @return 'added'|'exists'|'full' */
    public function add(int $feUser, string $site, int $product, int $now): string
    {
        if ($this->has($feUser, $site, $product)) {
            return 'exists';
        }
        if ($this->count($feUser, $site) >= self::MAX_ITEMS) {
            return 'full';
        }
        try {
            $this->connection()->insert(self::TABLE, ['crdate' => $now, 'fe_user' => $feUser, 'site' => $site, 'product' => $product]);
        } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
            return 'exists';
        }
        return 'added';
    }

    public function remove(int $feUser, string $site, int $product): bool
    {
        return $this->connection()->delete(self::TABLE, ['fe_user' => $feUser, 'site' => $site, 'product' => $product]) > 0;
    }

    public function has(int $feUser, string $site, int $product): bool
    {
        return $this->connection()->count('uid', self::TABLE, ['fe_user' => $feUser, 'site' => $site, 'product' => $product]) > 0;
    }

    public function count(int $feUser, string $site): int
    {
        return $this->connection()->count('uid', self::TABLE, ['fe_user' => $feUser, 'site' => $site]);
    }

    /** Product uids, newest first. @return list<int> */
    public function productsOf(int $feUser, string $site): array
    {
        return array_map('intval', $this->connection()->select(['product'], self::TABLE, ['fe_user' => $feUser, 'site' => $site], [], ['crdate' => 'DESC', 'uid' => 'DESC'])->fetchFirstColumn());
    }

    private function connection(): Connection
    {
        return $this->connectionPool->getConnectionForTable(self::TABLE);
    }
}
