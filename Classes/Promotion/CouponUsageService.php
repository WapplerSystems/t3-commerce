<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Promotion;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use WapplerSystems\Commerce\Cart\Exception\CartException;

/**
 * Books and releases coupon usages. book() runs inside the order transaction and locks the rule row
 * (SELECT … FOR UPDATE): two orders with the last use of a code cannot both get it. release() gives a use back when
 * the order is canceled (once – the usage row is marked). A generated code (coupon series) is locked as well, after the
 * rule (always in this order, so two orders cannot deadlock), and has its own limit.
 */
final class CouponUsageService
{
    public function __construct(private readonly ConnectionPool $connectionPool) {}

    /** @throws CartException coupon_used_up – the caller rolls the order back */
    public function book(Connection $connection, int $rule, int $order, int $feUser, string $email, string $code, int $now, ?int $coupon = null): void
    {
        $row = $connection->executeQuery(
            'SELECT uses_total, uses_per_customer FROM ' . PriceRuleRepository::TABLE . ' WHERE uid = ? FOR UPDATE',
            [$rule],
            [Connection::PARAM_INT]
        )->fetchAssociative();
        if ($row === false) {
            throw new CartException('coupon_used_up', [$code]);
        }
        $count = static fn(string $where, array $params, array $types) => (int)$connection->executeQuery(
            'SELECT COUNT(*) FROM ' . PriceRuleRepository::USAGE_TABLE . ' WHERE rule = ? AND released = 0' . $where,
            [$rule, ...$params],
            [Connection::PARAM_INT, ...$types]
        )->fetchOne();
        if ((int)$row['uses_total'] > 0 && $count('', [], []) >= (int)$row['uses_total']) {
            throw new CartException('coupon_used_up', [$code]);
        }
        if ($coupon !== null) {
            $limit = $connection->executeQuery(
                'SELECT uses_total FROM ' . CouponGenerator::TABLE . ' WHERE uid = ? AND rule = ? AND hidden = 0 FOR UPDATE',
                [$coupon, $rule],
                [Connection::PARAM_INT, Connection::PARAM_INT]
            )->fetchOne();
            // deleted or disabled since the summary was shown, or its own uses are gone
            if ($limit === false || ((int)$limit > 0 && $count(' AND coupon = ?', [$coupon], [Connection::PARAM_INT]) >= (int)$limit)) {
                throw new CartException('coupon_used_up', [$code]);
            }
        }
        $email = mb_strtolower(trim($email));
        if ((int)$row['uses_per_customer'] > 0) {
            $used = $feUser > 0
                ? $count(' AND fe_user = ?', [$feUser], [Connection::PARAM_INT])
                : $count(' AND fe_user = 0 AND email = ?', [$email], [Connection::PARAM_STR]);
            if ($used >= (int)$row['uses_per_customer']) {
                throw new CartException('coupon_used_up', [$code]);
            }
        }
        $connection->insert(PriceRuleRepository::USAGE_TABLE, [
            'crdate' => $now,
            'rule' => $rule,
            'order_uid' => $order,
            'fe_user' => $feUser,
            'email' => $email,
            'coupon_code' => $code,
            'coupon' => $coupon ?? 0,
        ]);
        $connection->executeStatement('UPDATE ' . PriceRuleRepository::TABLE . ' SET times_used = times_used + 1 WHERE uid = ?', [$rule], [Connection::PARAM_INT]);
        if ($coupon !== null) {
            $connection->executeStatement('UPDATE ' . CouponGenerator::TABLE . ' SET times_used = times_used + 1 WHERE uid = ?', [$coupon], [Connection::PARAM_INT]);
        }
    }

    /** @return int released usages */
    public function release(int $order): int
    {
        $connection = $this->connectionPool->getConnectionForTable(PriceRuleRepository::USAGE_TABLE);
        $released = 0;
        foreach ($connection->select(['uid', 'rule', 'coupon'], PriceRuleRepository::USAGE_TABLE, ['order_uid' => $order, 'released' => 0])->fetchAllAssociative() as $usage) {
            // conditional: a second cancel event does not give the use back twice
            if ($connection->update(PriceRuleRepository::USAGE_TABLE, ['released' => 1], ['uid' => (int)$usage['uid'], 'released' => 0]) === 1) {
                $connection->executeStatement(
                    'UPDATE ' . PriceRuleRepository::TABLE . ' SET times_used = times_used - 1 WHERE uid = ? AND times_used > 0',
                    [(int)$usage['rule']],
                    [Connection::PARAM_INT]
                );
                if ((int)$usage['coupon'] > 0) {
                    $connection->executeStatement(
                        'UPDATE ' . CouponGenerator::TABLE . ' SET times_used = times_used - 1 WHERE uid = ? AND times_used > 0',
                        [(int)$usage['coupon']],
                        [Connection::PARAM_INT]
                    );
                }
                $released++;
            }
        }
        return $released;
    }
}
