<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Customer;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * GDPR requests of a customer account (Art. 15/20 access and portability, Art. 17 erasure).
 *
 * export(): everything the shop keeps about the account, as one array (the account offers it as a JSON download):
 * account data, address book, orders with items, returns, withdrawals, quotes, product alerts, wishlist, reviews,
 * coupon uses, bought downloads, open carts. Secrets (password, token hashes) and internal columns are left out.
 *
 * erase(): personal data that has no other legal basis goes: address book, wishlist, product alerts, carts, sessions,
 * the account itself; reviews stay without author. Orders and what hangs on them (returns, withdrawals, coupon uses,
 * downloads, quotes) are business records with a statutory retention period: they stay, but are no longer linked to an
 * account – the customer can no longer see them, the shop still has its books.
 */
final class CustomerDataService
{
    /** columns never exported (secrets, technical) */
    private const HIDDEN = '/(password|hash|token|secret|^pid$|^deleted$|^hidden$|^sorting$|^t3ver_|^l10n_|^l18n_|^sys_language_uid$|^cruser_id$|^lockToDomain$|^TSconfig$|^felogin_|^mfa$|^uc$)/i';
    private const ACCOUNT_FIELDS = ['uid', 'username', 'email', 'name', 'first_name', 'middle_name', 'last_name', 'title', 'company', 'address', 'zip', 'city', 'country', 'telephone', 'www', 'crdate', 'lastlogin'];

    public function __construct(private readonly ConnectionPool $connectionPool) {}

    /** @return array<string, mixed> */
    public function export(int $feUser): array
    {
        $account = $this->rows('fe_users', ['uid' => $feUser])[0] ?? [];
        $orders = $this->rows('tx_wscommerce_order', ['fe_user' => $feUser]);
        $orderUids = array_map(static fn(array $o) => (int)$o['uid'], $orders);
        foreach ($orders as &$order) {
            $order['items'] = $this->rows('tx_wscommerce_order_item', ['order_uid' => (int)$order['uid']]);
        }
        unset($order);
        $carts = $this->rows('tx_wscommerce_cart', ['fe_user' => $feUser]);
        foreach ($carts as &$cart) {
            $cart['items'] = $this->rows('tx_wscommerce_cart_item', ['cart' => (int)$cart['uid']]);
        }
        unset($cart);
        return [
            'exported_at' => date('c'),
            'account' => array_intersect_key($account, array_flip(self::ACCOUNT_FIELDS)),
            'addresses' => $this->rows(AddressBook::TABLE, ['fe_user' => $feUser]),
            'orders' => $orders,
            'returns' => $orderUids === [] ? [] : $this->rowsIn('tx_wscommerce_return', 'order_uid', $orderUids),
            'withdrawals' => $this->rows('tx_wscommerce_withdrawal', ['fe_user' => $feUser]),
            'quotes' => $this->rows('tx_wscommerce_quote', ['fe_user' => $feUser]),
            'product_alerts' => $this->rows('tx_wscommerce_product_alert', ['fe_user' => $feUser]),
            'wishlist' => $this->rows('tx_wscommerce_wishlist_item', ['fe_user' => $feUser]),
            'reviews' => $this->rows('tx_wscommerce_domain_model_review', ['fe_user' => $feUser, 'deleted' => 0]),
            'coupon_uses' => $this->rows('tx_wscommerce_coupon_usage', ['fe_user' => $feUser]),
            'downloads' => $this->rows('tx_wscommerce_downloadable_purchase', ['customer' => $feUser]),
            'carts' => $carts,
        ];
    }

    /**
     * @param bool $deleteAccount false when the account row is deleted by the caller (backend DataHandler)
     * @return array<string, int> affected rows per table (for logs and tests)
     */
    public function erase(int $feUser, bool $deleteAccount = true): array
    {
        if ($feUser <= 0) {
            return [];
        }
        $done = [];
        $delete = function (string $table, array $where) use (&$done): void {
            $done[$table] = ($done[$table] ?? 0) + $this->connectionPool->getConnectionForTable($table)->delete($table, $where);
        };
        $unlink = function (string $table, string $field) use (&$done, $feUser): void {
            $done[$table] = ($done[$table] ?? 0) + $this->connectionPool->getConnectionForTable($table)->update($table, [$field => 0], [$field => $feUser]);
        };
        $delete(AddressBook::TABLE, ['fe_user' => $feUser]);
        $delete('tx_wscommerce_wishlist_item', ['fe_user' => $feUser]);
        $delete('tx_wscommerce_product_alert', ['fe_user' => $feUser]);
        foreach ($this->rows('tx_wscommerce_cart', ['fe_user' => $feUser], false) as $cart) {
            $delete('tx_wscommerce_cart_item', ['cart' => (int)$cart['uid']]);
        }
        $delete('tx_wscommerce_cart', ['fe_user' => $feUser]);
        // reviews are published content: they stay, without the link to the person
        $reviews = $this->connectionPool->getConnectionForTable('tx_wscommerce_domain_model_review');
        $done['tx_wscommerce_domain_model_review'] = $reviews->update('tx_wscommerce_domain_model_review', ['fe_user' => 0, 'author' => ''], ['fe_user' => $feUser]);
        // business records: kept for the retention period, no longer linked to the account
        $unlink('tx_wscommerce_order', 'fe_user');
        $unlink('tx_wscommerce_coupon_usage', 'fe_user');
        $unlink('tx_wscommerce_withdrawal', 'fe_user');
        $unlink('tx_wscommerce_quote', 'fe_user');
        $unlink('tx_wscommerce_downloadable_purchase', 'customer');
        if ($deleteAccount) {
            $delete('fe_sessions', ['ses_userid' => $feUser]);
            $delete('fe_users', ['uid' => $feUser]);
        }
        return $done;
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $table, array $where, bool $clean = true): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll();
        $qb->select('*')->from($table);
        foreach ($where as $field => $value) {
            $qb->andWhere($qb->expr()->eq($field, $qb->createNamedParameter($value, is_int($value) ? Connection::PARAM_INT : Connection::PARAM_STR)));
        }
        $rows = $qb->executeQuery()->fetchAllAssociative();
        return $clean ? array_map(self::clean(...), $rows) : $rows;
    }

    /** @return list<array<string, mixed>> */
    private function rowsIn(string $table, string $field, array $values): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll();
        return array_map(self::clean(...), $qb->select('*')->from($table)
            ->where($qb->expr()->in($field, $qb->createNamedParameter($values, \Doctrine\DBAL\ArrayParameterType::INTEGER)))
            ->executeQuery()->fetchAllAssociative());
    }

    /** Without secrets and technical columns; JSON columns decoded. */
    private static function clean(array $row): array
    {
        $result = [];
        foreach ($row as $field => $value) {
            if (preg_match(self::HIDDEN, (string)$field) === 1) {
                continue;
            }
            if (is_string($value) && $value !== '' && ($value[0] === '{' || $value[0] === '[')) {
                $decoded = json_decode($value, true);
                $value = is_array($decoded) ? $decoded : $value;
            }
            $result[$field] = $value;
        }
        return $result;
    }
}
