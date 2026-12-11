<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Value;

use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use WapplerSystems\Commerce\Attribute\AttributeDefinitionRepository;

/**
 * Change log of attribute values (tx_wscommerce_value_history). sys_history is not used on purpose: the core
 * history view and rollback only handle TCA columns and would show empty entries for attribute values.
 * Values are stored as JSON in read form; dates as "Y-m-d H:i:s".
 */
final class ValueHistoryRepository
{
    public const TABLE = 'tx_wscommerce_value_history';

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly AttributeDefinitionRepository $attributes,
        private readonly Context $context,
    ) {}

    /** @param array<int, array{old: mixed, new: mixed}> $changes */
    public function add(int $product, int $language, array $changes, ?BackendUserAuthentication $user, string $site = ''): void
    {
        $definitions = $this->attributes->findAll();
        $connection = $this->connectionPool->getConnectionForTable(self::TABLE);
        $now = (int)$this->context->getPropertyFromAspect('date', 'timestamp');
        foreach ($changes as $attributeUid => $change) {
            $connection->insert(self::TABLE, [
                'tstamp' => $now,
                'product' => $product,
                'language' => $language,
                'site' => $site,
                'attribute' => $attributeUid,
                'attribute_code' => $definitions[$attributeUid]->code ?? '',
                'old_value' => $this->encode($change['old']),
                'new_value' => $this->encode($change['new']),
                'userid' => (int)($user?->user['uid'] ?? 0),
                'originaluserid' => (int)($user?->getOriginalUserIdWhenInSwitchUserMode() ?? 0),
            ]);
        }
    }

    /**
     * Newest first.
     *
     * @return list<array{tstamp: int, language: int, attribute: int, attribute_code: string, old: mixed, new: mixed, userid: int, originaluserid: int}>
     */
    public function findForProduct(int $product, int $limit = 100): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $rows = $qb->select('tstamp', 'language', 'attribute', 'attribute_code', 'old_value', 'new_value', 'userid', 'originaluserid')
            ->from(self::TABLE)
            ->where($qb->expr()->eq('product', $qb->createNamedParameter($product, Connection::PARAM_INT)))
            ->orderBy('tstamp', 'DESC')
            ->addOrderBy('uid', 'DESC')
            ->setMaxResults($limit)
            ->executeQuery()
            ->fetchAllAssociative();
        return array_map(static fn(array $row) => [
            'tstamp' => (int)$row['tstamp'],
            'language' => (int)$row['language'],
            'attribute' => (int)$row['attribute'],
            'attribute_code' => (string)$row['attribute_code'],
            'old' => json_decode((string)$row['old_value'], true),
            'new' => json_decode((string)$row['new_value'], true),
            'userid' => (int)$row['userid'],
            'originaluserid' => (int)$row['originaluserid'],
        ], $rows);
    }

    private function encode(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            $value = $value->format('Y-m-d H:i:s');
        }
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }
}
