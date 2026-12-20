<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Payment;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

/** Rows of tx_wscommerce_payment_transaction (one per payment attempt) and tx_wscommerce_payment_event (webhooks). */
final readonly class PaymentTransactionRepository
{
    public const TABLE = 'tx_wscommerce_payment_transaction';
    public const EVENT_TABLE = 'tx_wscommerce_payment_event';

    public function __construct(private ConnectionPool $connectionPool) {}

    public function create(array $order, string $provider, int $now): int
    {
        $connection = $this->connection(self::TABLE);
        $connection->insert(self::TABLE, [
            'crdate' => $now,
            'tstamp' => $now,
            'order_uid' => (int)$order['uid'],
            'payment_method' => (int)$order['payment_method'],
            'provider' => $provider,
            'transaction_type' => 'sale',
            'status' => 'pending',
            'amount' => (string)$order['grand_total'],
            'currency' => (string)$order['currency'],
        ]);
        return (int)$connection->lastInsertId();
    }

    public function findByUid(int $uid): ?array
    {
        $row = $this->connection(self::TABLE)->select(['*'], self::TABLE, ['uid' => $uid])->fetchAssociative();
        return $row === false ? null : $row;
    }

    /** The newest payment attempt of an order (refunds are not attempts). */
    public function findLatestForOrder(int $order): ?array
    {
        $qb = $this->connection(self::TABLE)->createQueryBuilder();
        $row = $qb->select('*')->from(self::TABLE)
            ->where(
                $qb->expr()->eq('order_uid', $qb->createNamedParameter($order, Connection::PARAM_INT)),
                $qb->expr()->eq('transaction_type', $qb->createNamedParameter('sale')),
            )
            ->orderBy('uid', 'DESC')->setMaxResults(1)
            ->executeQuery()->fetchAssociative();
        return $row === false ? null : $row;
    }

    /** @return list<array<string, mixed>> */
    public function findForOrder(int $order): array
    {
        return $this->connection(self::TABLE)->select(['*'], self::TABLE, ['order_uid' => $order], [], ['uid' => 'DESC'])->fetchAllAssociative();
    }

    public function findByReference(string $provider, string $reference): ?array
    {
        if ($reference === '') {
            return null;
        }
        $row = $this->connection(self::TABLE)->select(['*'], self::TABLE, ['provider' => $provider, 'reference' => $reference, 'transaction_type' => 'sale'])->fetchAssociative();
        return $row === false ? null : $row;
    }

    /** The refund row with this provider reference (refund id at the provider). */
    public function findRefundByReference(string $provider, string $reference): ?array
    {
        if ($reference === '') {
            return null;
        }
        $row = $this->connection(self::TABLE)->select(['*'], self::TABLE, ['provider' => $provider, 'reference' => $reference, 'transaction_type' => 'refund'])->fetchAssociative();
        return $row === false ? null : $row;
    }

    /** The sale that paid the order (newest paid one). */
    public function findPaidSale(int $order): ?array
    {
        $row = $this->connection(self::TABLE)->select(['*'], self::TABLE, ['order_uid' => $order, 'transaction_type' => 'sale', 'status' => 'paid'], [], ['uid' => 'DESC'], 1)->fetchAssociative();
        return $row === false ? null : $row;
    }

    /** Sum of the online refunds of a sale that were accepted (done or pending). */
    public function refundedAmount(int $sale): string
    {
        $sum = $this->connection(self::TABLE)->executeQuery(
            'SELECT COALESCE(SUM(amount), 0) FROM ' . self::TABLE . ' WHERE parent_transaction = ? AND transaction_type = ? AND status IN (?)',
            [$sale, 'refund', ['refunded', 'pending']],
            [Connection::PARAM_INT, Connection::PARAM_STR, \Doctrine\DBAL\ArrayParameterType::STRING]
        )->fetchOne();
        return bcadd((string)$sum, '0', 2);
    }

    /** @param array<string, mixed> $sale */
    public function createRefund(array $sale, string $amount, string $status, string $reference, string $message, string $payload, int $now): int
    {
        $connection = $this->connection(self::TABLE);
        $connection->insert(self::TABLE, [
            'crdate' => $now,
            'tstamp' => $now,
            'order_uid' => (int)$sale['order_uid'],
            'payment_method' => (int)$sale['payment_method'],
            'provider' => (string)$sale['provider'],
            'transaction_type' => 'refund',
            'status' => $status,
            'amount' => $amount,
            'currency' => (string)$sale['currency'],
            'reference' => mb_substr($reference, 0, 255),
            'parent_transaction' => (int)$sale['uid'],
            'error_message' => $message,
            'payload' => $payload,
        ]);
        return (int)$connection->lastInsertId();
    }

    public function update(int $uid, array $fields, int $now): void
    {
        $this->connection(self::TABLE)->update(self::TABLE, $fields + ['tstamp' => $now], ['uid' => $uid]);
    }

    /**
     * Moves a transaction to its final status, once: from "pending" to anything; to "paid" also from "failed" or
     * "canceled" (the money arrived although the customer left the payment page). A late "failed" after "paid"
     * changes nothing.
     *
     * @return bool true if this call changed it
     */
    public function finish(int $uid, string $status, string $error, int $now): bool
    {
        $from = $status === 'paid' ? ['pending', 'failed', 'canceled'] : ['pending'];
        return $this->connection(self::TABLE)->executeStatement(
            'UPDATE ' . self::TABLE . ' SET status = ?, error_message = ?, tstamp = ? WHERE uid = ? AND status IN (?)',
            [$status, $error, $now, $uid, $from],
            [Connection::PARAM_STR, Connection::PARAM_STR, Connection::PARAM_INT, Connection::PARAM_INT, \Doctrine\DBAL\ArrayParameterType::STRING]
        ) === 1;
    }

    /**
     * Records a webhook event; false if the event was seen before (UNIQUE provider + event id).
     */
    public function recordEvent(string $provider, WebhookNotification $notification, int $transaction, int $now): bool
    {
        try {
            $this->connection(self::EVENT_TABLE)->insert(self::EVENT_TABLE, [
                'crdate' => $now,
                'provider' => $provider,
                'event_id' => mb_substr($notification->eventId, 0, 191),
                'event_type' => mb_substr($notification->eventType, 0, 64),
                'transaction_uid' => $transaction,
                'payload' => $notification->payload,
            ]);
            return true;
        } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
            return false;
        }
    }

    /** Forget an event, so the provider's next delivery of it is processed (it came too early). */
    public function forgetEvent(string $provider, string $eventId): void
    {
        $this->connection(self::EVENT_TABLE)->delete(self::EVENT_TABLE, ['provider' => $provider, 'event_id' => mb_substr($eventId, 0, 191)]);
    }

    public function markEventProcessed(string $provider, string $eventId, int $now, string $error = ''): void
    {
        $this->connection(self::EVENT_TABLE)->update(self::EVENT_TABLE, ['processed_at' => $now, 'error_message' => $error], ['provider' => $provider, 'event_id' => mb_substr($eventId, 0, 191)]);
    }

    private function connection(string $table): Connection
    {
        return $this->connectionPool->getConnectionForTable($table);
    }
}
