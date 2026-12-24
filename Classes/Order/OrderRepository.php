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

    /** @var array<string, array{0: string, 1: string|int}> */
    private array $scopes = [];

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly \Psr\EventDispatcher\EventDispatcherInterface $eventDispatcher,
    ) {}

    /**
     * Column and value that make an order one of the customer's (ResolveCustomerOrderScopeEvent; default fe_user).
     *
     * @return array{0: string, 1: string|int}
     */
    public function customerScope(int $feUser, string $site): array
    {
        $key = $feUser . '|' . $site;
        if (!isset($this->scopes[$key])) {
            $event = $this->eventDispatcher->dispatch(new Event\ResolveCustomerOrderScopeEvent($feUser, $site));
            $this->scopes[$key] = [$event->getColumn(), $event->getValue()];
        }
        return $this->scopes[$key];
    }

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

    /**
     * Orders of a customer account on one site, newest first (the account page; guest orders stay out, even with
     * the same e-mail address – the address was never verified).
     *
     * @return list<array<string, mixed>>
     */
    public function findByCustomer(int $feUser, string $site, int $limit, int $offset = 0): array
    {
        [$column, $value] = $this->customerScope($feUser, $site);
        if ($feUser <= 0 || $value === '' || $value === 0) {
            return [];
        }
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        return $qb->select('*')->from(self::TABLE)
            ->where(
                $qb->expr()->eq($column, $qb->createNamedParameter($value, is_int($value) ? Connection::PARAM_INT : Connection::PARAM_STR)),
                $qb->expr()->eq('site', $qb->createNamedParameter($site)),
            )
            ->orderBy('crdate', 'DESC')
            ->addOrderBy('uid', 'DESC')
            ->setMaxResults($limit)
            ->setFirstResult($offset)
            ->executeQuery()
            ->fetchAllAssociative();
    }

    public function countByCustomer(int $feUser, string $site): int
    {
        [$column, $value] = $this->customerScope($feUser, $site);
        if ($feUser <= 0 || $value === '' || $value === 0) {
            return 0;
        }
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        return (int)$qb->count('uid')->from(self::TABLE)
            ->where(
                $qb->expr()->eq($column, $qb->createNamedParameter($value, is_int($value) ? Connection::PARAM_INT : Connection::PARAM_STR)),
                $qb->expr()->eq('site', $qb->createNamedParameter($site)),
            )
            ->executeQuery()
            ->fetchOne();
    }

    /** One order of a customer account (or its company, see customerScope) – null if it belongs to somebody else or another site. */
    public function findForCustomer(int $order, int $feUser, string $site): ?array
    {
        [$column, $value] = $this->customerScope($feUser, $site);
        $row = $feUser > 0 && $value !== '' && $value !== 0 ? $this->findByUid($order) : null;
        return $row !== null && (string)($row[$column] ?? '') === (string)$value && (string)$row['site'] === $site ? $row : null;
    }

    /** The last order the customer placed themselves on a site (not a colleague's): its addresses prefill the next checkout. */
    public function findLatestForCustomer(int $feUser, string $site): ?array
    {
        if ($feUser <= 0) {
            return null;
        }
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $row = $qb->select('*')->from(self::TABLE)
            ->where(
                $qb->expr()->eq('fe_user', $qb->createNamedParameter($feUser, Connection::PARAM_INT)),
                $qb->expr()->eq('site', $qb->createNamedParameter($site)),
            )
            ->orderBy('crdate', 'DESC')
            ->addOrderBy('uid', 'DESC')
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();
        return $row === false ? null : $row;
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
