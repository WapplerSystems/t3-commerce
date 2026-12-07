<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Attribute;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;

/** Which attributes belong to an attribute set (set → groups → attributes via MM). Cached per request. */
final class AttributeSetRepository
{
    public const SET_TABLE = 'tx_wscommerce_domain_model_attributeset';
    public const GROUP_TABLE = 'tx_wscommerce_domain_model_attributegroup';
    public const MM_TABLE = 'tx_wscommerce_attributegroup_attribute_mm';

    /** @var array<int, list<int>> */
    private array $attributeUidsBySet = [];

    public function __construct(private readonly ConnectionPool $connectionPool) {}

    /** @return list<int> attribute uids in group and attribute order; empty for set 0 */
    public function getAttributeUids(int $set): array
    {
        if ($set <= 0) {
            return [];
        }
        if (isset($this->attributeUidsBySet[$set])) {
            return $this->attributeUidsBySet[$set];
        }
        $qb = $this->connectionPool->getQueryBuilderForTable(self::GROUP_TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $rows = $qb->select('mm.uid_foreign')
            ->from(self::GROUP_TABLE, 'g')
            // join the set so a deleted set yields no attributes (DeletedRestriction applies to joined TCA tables too)
            ->join('g', self::SET_TABLE, 's', $qb->expr()->eq('s.uid', $qb->quoteIdentifier('g.attribute_set')))
            ->join('g', self::MM_TABLE, 'mm', $qb->expr()->eq('mm.uid_local', $qb->quoteIdentifier('g.uid')))
            ->where($qb->expr()->eq('g.attribute_set', $qb->createNamedParameter($set, Connection::PARAM_INT)))
            ->orderBy('g.sorting')
            ->addOrderBy('mm.sorting')
            ->executeQuery()
            ->fetchFirstColumn();
        return $this->attributeUidsBySet[$set] = array_values(array_unique(array_map(intval(...), $rows)));
    }

    public function reset(): void
    {
        $this->attributeUidsBySet = [];
    }
}
