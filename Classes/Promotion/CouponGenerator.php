<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Promotion;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * Generates a coupon series for a cart rule: random codes from an alphabet without look-alike characters (no 0/O,
 * 1/I/L), with an optional prefix, unique over all generated codes and all single rule codes. The codes are written
 * directly (not through the DataHandler), a few thousand in a second; a collision with the unique key is retried.
 */
final class CouponGenerator
{
    public const TABLE = 'tx_wscommerce_domain_model_coupon';
    public const MAX_COUNT = 10000;
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    private const CHUNK = 500;

    public function __construct(private readonly ConnectionPool $connectionPool) {}

    /**
     * @return list<string> the new codes
     * @throws \InvalidArgumentException rule is not a cart rule with generated codes, or a count/length out of range
     */
    public function generate(int $rule, int $count, int $length = 10, string $prefix = '', int $uses = 1): array
    {
        $row = $this->connectionPool->getConnectionForTable(PriceRuleRepository::TABLE)
            ->select(['uid', 'pid', 'rule_type', 'generated_codes', 'sys_language_uid'], PriceRuleRepository::TABLE, ['uid' => $rule, 'deleted' => 0])
            ->fetchAssociative();
        if ($row === false || $row['rule_type'] !== PriceRule::TYPE_CART || !(int)$row['generated_codes'] || (int)$row['sys_language_uid'] > 0) {
            throw new \InvalidArgumentException(sprintf('Price rule %d is not a cart rule with generated codes.', $rule), 1765708801);
        }
        if ($count < 1 || $count > self::MAX_COUNT) {
            throw new \InvalidArgumentException(sprintf('Count must be between 1 and %d.', self::MAX_COUNT), 1765708802);
        }
        $prefix = CartRuleEngine::normalizeCode(preg_replace('/\s+/', '', $prefix) ?? '');
        $length = max(6, min(32, $length));
        if (mb_strlen($prefix) + $length > 64) {
            throw new \InvalidArgumentException('Prefix and length together must not exceed 64 characters.', 1765708803);
        }
        // 31^6 ≈ 900 million: even 10,000 codes of the shortest length rarely collide; a full space would loop
        $connection = $this->connectionPool->getConnectionForTable(self::TABLE);
        $now = time();
        $created = [];
        $attempts = 0;
        while (count($created) < $count) {
            if (++$attempts > 20) {
                throw new \RuntimeException('Could not generate enough unique codes – use a longer code.', 1765708804);
            }
            $candidates = [];
            while (count($candidates) < min(self::CHUNK, $count - count($created))) {
                $candidates[$prefix . $this->random($length)] = true;
            }
            $fresh = array_values(array_diff(array_keys($candidates), $this->taken(array_keys($candidates))));
            foreach ($fresh as $code) {
                try {
                    $connection->insert(self::TABLE, [
                        'pid' => (int)$row['pid'], 'tstamp' => $now, 'crdate' => $now,
                        'rule' => $rule, 'code' => $code, 'uses_total' => max(0, $uses),
                    ]);
                    $created[] = $code;
                } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
                    // taken in the meantime (parallel run): the next round makes up for it
                }
            }
            if ($fresh !== []) {
                $attempts = 0;
            }
        }
        return $created;
    }

    /** True if a generated code or a rule's single code already uses this code. */
    public function isTaken(string $code): bool
    {
        return $this->taken([CartRuleEngine::normalizeCode($code)]) !== [];
    }

    private function random(int $length): string
    {
        $max = strlen(self::ALPHABET) - 1;
        $code = '';
        for ($i = 0; $i < $length; $i++) {
            $code .= self::ALPHABET[random_int(0, $max)];
        }
        return $code;
    }

    /**
     * @param list<string> $codes
     * @return list<string> those already in use
     */
    private function taken(array $codes): array
    {
        if ($codes === []) {
            return [];
        }
        $taken = [];
        foreach ([[self::TABLE, 'code', []], [PriceRuleRepository::TABLE, 'coupon_code', ['deleted' => 0]]] as [$table, $field, $where]) {
            $qb = $this->connectionPool->getQueryBuilderForTable($table);
            $qb->getRestrictions()->removeAll();
            $qb->select($field)->from($table)->where($qb->expr()->in($field, $qb->createNamedParameter($codes, \Doctrine\DBAL\ArrayParameterType::STRING)));
            foreach ($where as $column => $value) {
                $qb->andWhere($qb->expr()->eq($column, $qb->createNamedParameter($value, Connection::PARAM_INT)));
            }
            foreach ($qb->executeQuery()->fetchFirstColumn() as $value) {
                $taken[] = strtoupper((string)$value);
            }
        }
        return array_values(array_unique($taken));
    }
}
