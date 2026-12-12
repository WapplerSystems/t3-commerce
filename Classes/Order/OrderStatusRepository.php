<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Order;

use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;

/**
 * Own order statuses (records tx_wscommerce_domain_model_orderstatus on the root level). A hidden status cannot be
 * chosen any more; orders that have it keep it and show its label.
 */
final class OrderStatusRepository
{
    public const TABLE = 'tx_wscommerce_domain_model_orderstatus';

    /** @var array<string, array{key: string, label: string, frontend_label: string, hidden: bool}>|null */
    private ?array $all = null;

    public function __construct(private readonly ConnectionPool $connectionPool) {}

    /** Keys that can be chosen (not hidden), in backend order. @return list<string> */
    public function keys(): array
    {
        return array_keys(array_filter($this->all(), static fn(array $s) => !$s['hidden']));
    }

    /** @return array{key: string, label: string, frontend_label: string, hidden: bool}|null */
    public function find(string $key): ?array
    {
        return $this->all()[$key] ?? null;
    }

    /** @return array<string, array{key: string, label: string, frontend_label: string, hidden: bool}> */
    private function all(): array
    {
        if ($this->all === null) {
            $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
            $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
            $this->all = [];
            foreach ($qb->select('status_key', 'label', 'frontend_label', 'hidden')->from(self::TABLE)->orderBy('sorting')->executeQuery()->fetchAllAssociative() as $row) {
                $key = (string)$row['status_key'];
                // own statuses must not shadow the built-in ones
                if ($key === '' || in_array($key, OrderStatus::STATUSES, true)) {
                    continue;
                }
                $this->all[$key] = ['key' => $key, 'label' => (string)$row['label'], 'frontend_label' => (string)$row['frontend_label'], 'hidden' => (bool)$row['hidden']];
            }
        }
        return $this->all;
    }
}
