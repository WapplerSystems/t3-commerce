<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Promotion\Condition;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * Earlier orders of a customer for the cart rule conditions "number of orders" and "revenue" (e.g. a first-order
 * coupon: orders = 0). A logged-in customer is found by account and e-mail (orders placed as guest count too), a guest
 * by e-mail; without either the history is empty. Canceled orders do not count, refunds are taken off the revenue.
 * Only orders of the same store when the store is known (several brands in one installation).
 */
final class CustomerHistory
{
    /** @var array<string, array{orders: int, revenue: string}> */
    private array $cache = [];

    public function __construct(private readonly ConnectionPool $connectionPool) {}

    /** @return array{orders: int, revenue: string} */
    public function stats(int $feUser, string $email, string $site = ''): array
    {
        $email = mb_strtolower(trim($email));
        if ($feUser <= 0 && $email === '') {
            return ['orders' => 0, 'revenue' => '0.00'];
        }
        $key = $feUser . '|' . $email . '|' . $site;
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }
        $qb = $this->connectionPool->getQueryBuilderForTable('tx_wscommerce_order');
        $who = [];
        if ($feUser > 0) {
            $who[] = $qb->expr()->eq('fe_user', $qb->createNamedParameter($feUser, Connection::PARAM_INT));
        }
        if ($email !== '') {
            $who[] = $qb->expr()->eq('email', $qb->createNamedParameter($email));
        }
        $qb->selectLiteral('COUNT(*) AS orders', 'COALESCE(SUM(grand_total - refunded_total), 0) AS revenue')
            ->from('tx_wscommerce_order')
            ->where($qb->expr()->or(...$who), $qb->expr()->neq('status', $qb->createNamedParameter('canceled')));
        if ($site !== '') {
            $qb->andWhere($qb->expr()->eq('site', $qb->createNamedParameter($site)));
        }
        $row = $qb->executeQuery()->fetchAssociative() ?: [];
        return $this->cache[$key] = ['orders' => (int)($row['orders'] ?? 0), 'revenue' => bcadd((string)($row['revenue'] ?? '0'), '0', 2)];
    }

    /** After an order: the next calculation must see it. */
    public function reset(): void
    {
        $this->cache = [];
    }
}
