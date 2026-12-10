<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Returns;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

final readonly class ReturnRepository
{
    public const TABLE = 'tx_wscommerce_return';
    /** returns still holding their pieces: they cannot be requested a second time */
    public const OPEN = ['requested', 'approved'];

    public function __construct(private ConnectionPool $connectionPool) {}

    public function findByUid(int $uid): ?array
    {
        $row = $this->connection()->select(['*'], self::TABLE, ['uid' => $uid])->fetchAssociative();
        return $row === false ? null : self::decode($row);
    }

    /** @return list<array<string, mixed>> newest first */
    public function findForOrder(int $order): array
    {
        return array_map(self::decode(...), $this->connection()->select(['*'], self::TABLE, ['order_uid' => $order], [], ['uid' => 'DESC'])->fetchAllAssociative());
    }

    /**
     * Open returns per order (order list badge).
     *
     * @param list<int> $orders
     * @return array<int, int>
     */
    public function countOpen(array $orders): array
    {
        if ($orders === []) {
            return [];
        }
        $qb = $this->connection()->createQueryBuilder();
        $rows = $qb->select('order_uid')->addSelectLiteral('COUNT(*) AS open_returns')
            ->from(self::TABLE)
            ->where(
                $qb->expr()->in('order_uid', $qb->createNamedParameter($orders, Connection::PARAM_INT_ARRAY)),
                $qb->expr()->in('status', $qb->createNamedParameter(self::OPEN, Connection::PARAM_STR_ARRAY)),
            )
            ->groupBy('order_uid')
            ->executeQuery()->fetchAllAssociative();
        return array_column(array_map(static fn(array $r) => ['o' => (int)$r['order_uid'], 'c' => (int)$r['open_returns']], $rows), 'c', 'o');
    }

    /** @return array<int, int> order item uid => pieces in open returns */
    public function openQuantities(int $order): array
    {
        $result = [];
        foreach ($this->findForOrder($order) as $return) {
            if (!in_array($return['status'], self::OPEN, true)) {
                continue;
            }
            foreach ($return['lines'] as $line) {
                $result[(int)$line['order_item']] = ($result[(int)$line['order_item']] ?? 0) + (int)$line['quantity'];
            }
        }
        return $result;
    }

    private static function decode(array $row): array
    {
        $row['lines'] = json_decode((string)$row['items'], true) ?: [];
        return $row;
    }

    private function connection(): Connection
    {
        return $this->connectionPool->getConnectionForTable(self::TABLE);
    }
}
