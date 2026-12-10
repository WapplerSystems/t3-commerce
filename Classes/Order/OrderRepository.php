<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Order;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;

final class OrderRepository
{
    public const TABLE = 'tx_wscommerce_order';
    public const ITEM_TABLE = 'tx_wscommerce_order_item';

    public function __construct(private readonly ConnectionPool $connectionPool) {}

    /** The order behind the link of the confirmation page (token from the URL, only its hash is stored). */
    public function findByToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        return $this->findOneBy('access_token_hash', hash('sha256', $token));
    }

    public function findByUid(int $uid): ?array
    {
        return $this->findOneBy('uid', $uid);
    }

    /** @return list<array<string, mixed>> */
    public function findItems(int $order): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::ITEM_TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        return $qb->select('*')->from(self::ITEM_TABLE)
            ->where($qb->expr()->eq('order_uid', $qb->createNamedParameter($order, Connection::PARAM_INT)))
            ->orderBy('sorting')
            ->executeQuery()
            ->fetchAllAssociative();
    }

    public function updatePaymentStatus(int $order, string $status): void
    {
        $this->connectionPool->getConnectionForTable(self::TABLE)->update(self::TABLE, ['payment_status' => $status, 'tstamp' => time()], ['uid' => $order]);
    }

    private function findOneBy(string $field, string|int $value): ?array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $row = $qb->select('*')->from(self::TABLE)
            ->where($qb->expr()->eq($field, $qb->createNamedParameter($value, is_int($value) ? Connection::PARAM_INT : Connection::PARAM_STR)))
            ->executeQuery()
            ->fetchAssociative();
        return $row === false ? null : $row;
    }
}
