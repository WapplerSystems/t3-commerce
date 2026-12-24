<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Order\Event;

/**
 * Which orders a logged-in customer sees in the account (list, detail, invoice and download links). Default: the
 * orders placed with their own fe_users account. A B2B integration widens this to the company, e.g. all orders with
 * the same customer number in an own order column: setScope('tx_myext_customer_no', '10042').
 * An empty value shows nothing.
 */
final class ResolveCustomerOrderScopeEvent
{
    private string $column = 'fe_user';
    private string|int $value;

    public function __construct(
        public readonly int $feUser,
        public readonly string $site,
    ) {
        $this->value = $feUser;
    }

    /** @param string $column column of tx_wscommerce_order */
    public function setScope(string $column, string|int $value): void
    {
        if (preg_match('/^[a-z][a-z0-9_]*$/', $column) !== 1) {
            throw new \InvalidArgumentException('Invalid order column "' . $column . '"', 1766580001);
        }
        $this->column = $column;
        $this->value = $value;
    }

    public function getColumn(): string
    {
        return $this->column;
    }

    public function getValue(): string|int
    {
        return $this->value;
    }
}
