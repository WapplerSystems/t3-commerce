<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Shipping;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

/** Rows of tx_wscommerce_shipment and tx_wscommerce_shipment_item. */
final readonly class ShipmentRepository
{
    public const TABLE = 'tx_wscommerce_shipment';
    public const ITEM_TABLE = 'tx_wscommerce_shipment_item';

    public function __construct(private ConnectionPool $connectionPool) {}

    /** Shipments of an order, oldest first, each with "items". @return list<array<string, mixed>> */
    public function findForOrder(int $order): array
    {
        $shipments = $this->connection()->select(['*'], self::TABLE, ['order_uid' => $order], [], ['sequence' => 'ASC'])->fetchAllAssociative();
        foreach ($shipments as &$shipment) {
            $shipment['items'] = $this->findItems((int)$shipment['uid']);
        }
        return $shipments;
    }

    /** @return list<array<string, mixed>> */
    public function findItems(int $shipment): array
    {
        return $this->connection()->select(['*'], self::ITEM_TABLE, ['shipment_uid' => $shipment], [], ['uid' => 'ASC'])->fetchAllAssociative();
    }

    /** Shipped pieces per order item. @return array<int, int> */
    public function shippedItems(int $order): array
    {
        $qb = $this->connection()->createQueryBuilder();
        $rows = $qb->select('i.order_item')->addSelectLiteral('SUM(i.quantity) AS shipped')
            ->from(self::ITEM_TABLE, 'i')
            ->join('i', self::TABLE, 's', $qb->expr()->eq('s.uid', $qb->quoteIdentifier('i.shipment_uid')))
            ->where($qb->expr()->eq('s.order_uid', $qb->createNamedParameter($order, Connection::PARAM_INT)))
            ->groupBy('i.order_item')
            ->executeQuery()->fetchAllAssociative();
        return array_map('intval', array_column($rows, 'shipped', 'order_item'));
    }

    private function connection(): Connection
    {
        return $this->connectionPool->getConnectionForTable(self::TABLE);
    }
}
