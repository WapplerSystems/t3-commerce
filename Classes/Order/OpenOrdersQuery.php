<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Order;

use Doctrine\DBAL\ArrayParameterType;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Type\Bitmask\Permission;

/**
 * What needs attention, for the dashboard: new orders, paid but not shipped, prepayment still open – only in order
 * folders the backend user may see (page access + select on the order table).
 */
final readonly class OpenOrdersQuery
{
    public function __construct(private ConnectionPool $connectionPool) {}

    /** @return list<int> order folders the user may read */
    public function readableFolders(BackendUserAuthentication $user): array
    {
        if (!$user->check('tables_select', OrderRepository::TABLE)) {
            return [];
        }
        $qb = $this->queryBuilder();
        $pids = array_map('intval', $qb->select('pid')->from(OrderRepository::TABLE)->groupBy('pid')->executeQuery()->fetchFirstColumn());
        return array_values(array_filter(
            $pids,
            static fn(int $pid) => $pid > 0 && BackendUtility::readPageAccess($pid, $user->getPagePermsClause(Permission::PAGE_SHOW)) !== false
        ));
    }

    /**
     * @param list<int> $folders
     * @return array{new: int, toShip: int, awaitingPayment: int}
     */
    public function counts(array $folders): array
    {
        if ($folders === []) {
            return ['new' => 0, 'toShip' => 0, 'awaitingPayment' => 0];
        }
        $count = function (callable $where) use ($folders): int {
            $qb = $this->queryBuilder();
            $qb->count('uid')->from(OrderRepository::TABLE)
                ->where($qb->expr()->in('pid', $qb->createNamedParameter($folders, ArrayParameterType::INTEGER)));
            $where($qb);
            return (int)$qb->executeQuery()->fetchOne();
        };
        return [
            'new' => $count(static fn(QueryBuilder $qb) => $qb->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('new')))),
            'toShip' => $count(static fn(QueryBuilder $qb) => $qb->andWhere(
                $qb->expr()->in('status', $qb->createNamedParameter(['new', 'processing'], ArrayParameterType::STRING)),
                $qb->expr()->eq('payment_status', $qb->createNamedParameter('paid')),
                $qb->expr()->neq('shipping_title', $qb->createNamedParameter('')),
            )),
            'awaitingPayment' => $count(static fn(QueryBuilder $qb) => $qb->andWhere(
                $qb->expr()->eq('payment_provider', $qb->createNamedParameter('prepayment')),
                $qb->expr()->eq('payment_status', $qb->createNamedParameter('pending')),
                $qb->expr()->neq('status', $qb->createNamedParameter('canceled')),
            )),
        ];
    }

    /**
     * Newest orders that are neither shipped, completed nor canceled.
     *
     * @param list<int> $folders
     * @return list<array<string, mixed>>
     */
    public function latestOpen(array $folders, int $limit): array
    {
        if ($folders === []) {
            return [];
        }
        $qb = $this->queryBuilder();
        return $qb->select('uid', 'pid', 'order_number', 'crdate', 'status', 'payment_status', 'billing_first_name', 'billing_last_name', 'billing_company', 'grand_total', 'currency')
            ->from(OrderRepository::TABLE)
            ->where(
                $qb->expr()->in('pid', $qb->createNamedParameter($folders, ArrayParameterType::INTEGER)),
                $qb->expr()->in('status', $qb->createNamedParameter(['new', 'processing'], ArrayParameterType::STRING)),
            )
            ->orderBy('crdate', 'DESC')->addOrderBy('uid', 'DESC')
            ->setMaxResults($limit)
            ->executeQuery()
            ->fetchAllAssociative();
    }

    private function queryBuilder(): QueryBuilder
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(OrderRepository::TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        return $qb;
    }
}
