<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Promotion;

use Doctrine\DBAL\ArrayParameterType;
use TYPO3\CMS\Core\Database\Connection;
use WapplerSystems\Commerce\Checkout\MethodRecordRepository;

/**
 * Active price rules (hidden/start/end by the frontend restrictions of the current context), in list order = priority,
 * titles in the current language. Catalog rules apply everywhere a product is sold; cart rules come from the
 * configuration folder(s) of the site, like shipping and payment methods.
 */
final class PriceRuleRepository extends MethodRecordRepository
{
    public const TABLE = 'tx_wscommerce_domain_model_pricerule';
    public const USAGE_TABLE = 'tx_wscommerce_coupon_usage';

    /** @var array<string, list<PriceRule>> */
    private array $cache = [];

    /**
     * @param list<int> $storagePids empty = all folders
     * @return list<PriceRule>
     */
    public function findActive(string $type, array $storagePids = []): array
    {
        $key = $type . '|' . implode(',', $storagePids) . '|' . intdiv((int)$this->context->getPropertyFromAspect('date', 'timestamp'), 60);
        if (!isset($this->cache[$key])) {
            $rows = array_values(array_filter($this->findVisible(self::TABLE, $storagePids), static fn(array $row) => $row['rule_type'] === $type));
            $categories = $this->categories(array_map(static fn(array $row) => (int)$row['uid'], $rows));
            $this->cache[$key] = array_map(static fn(array $row) => PriceRule::fromRow($row, $categories[(int)$row['uid']] ?? []), $rows);
        }
        return $this->cache[$key];
    }

    /** Usages of a coupon rule that count (not released) – in total and for one customer (fe_user, else e-mail). */
    public function countUsages(int $rule, int $feUser = 0, string $email = ''): int
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::USAGE_TABLE);
        $qb->count('uid')->from(self::USAGE_TABLE)->where(
            $qb->expr()->eq('rule', $qb->createNamedParameter($rule, Connection::PARAM_INT)),
            $qb->expr()->eq('released', 0),
        );
        if ($feUser > 0) {
            $qb->andWhere($qb->expr()->eq('fe_user', $qb->createNamedParameter($feUser, Connection::PARAM_INT)));
        } elseif ($email !== '') {
            $qb->andWhere($qb->expr()->eq('email', $qb->createNamedParameter(mb_strtolower($email))));
        }
        return (int)$qb->executeQuery()->fetchOne();
    }

    /**
     * A generated code (coupon series), not disabled; the rule it belongs to is checked by the caller.
     *
     * @return array{uid: int, rule: int, uses_total: int}|null
     */
    public function findGeneratedCoupon(string $code): ?array
    {
        if ($code === '') {
            return null;
        }
        $qb = $this->connectionPool->getQueryBuilderForTable(CouponGenerator::TABLE);
        $row = $qb->select('uid', 'rule', 'uses_total')->from(CouponGenerator::TABLE)
            ->where($qb->expr()->eq('code', $qb->createNamedParameter($code)))
            ->setMaxResults(1)
            ->executeQuery()->fetchAssociative();
        return $row === false ? null : ['uid' => (int)$row['uid'], 'rule' => (int)$row['rule'], 'uses_total' => (int)$row['uses_total']];
    }

    /** Usages of one generated code that count (not released). */
    public function countCouponUsages(int $coupon): int
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::USAGE_TABLE);
        return (int)$qb->count('uid')->from(self::USAGE_TABLE)->where(
            $qb->expr()->eq('coupon', $qb->createNamedParameter($coupon, Connection::PARAM_INT)),
            $qb->expr()->eq('released', 0),
        )->executeQuery()->fetchOne();
    }

    /**
     * @param list<int> $rules
     * @return array<int, list<int>> rule uid => sys_category uids
     */
    private function categories(array $rules): array
    {
        if ($rules === []) {
            return [];
        }
        $qb = $this->connectionPool->getQueryBuilderForTable('sys_category_record_mm');
        $rows = $qb->select('uid_local', 'uid_foreign')->from('sys_category_record_mm')
            ->where(
                $qb->expr()->eq('tablenames', $qb->createNamedParameter(self::TABLE)),
                $qb->expr()->eq('fieldname', $qb->createNamedParameter('categories')),
                $qb->expr()->in('uid_foreign', $qb->createNamedParameter($rules, ArrayParameterType::INTEGER)),
            )
            ->executeQuery()->fetchAllAssociative();
        $result = [];
        foreach ($rows as $row) {
            $result[(int)$row['uid_foreign']][] = (int)$row['uid_local'];
        }
        return $result;
    }
}
