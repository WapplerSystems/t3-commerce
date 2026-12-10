<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Product;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\EndTimeRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\HiddenRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\StartTimeRestriction;

/**
 * Raw product rows for pricing and the type logic (default language; prices are l10n_mode=exclude).
 * $onlyAvailable = hidden/start/end respected – what a customer may buy. The backend passes false.
 */
final class ProductRowRepository
{
    public const TABLE = 'tx_wscommerce_domain_model_product';
    public const LINK_TABLE = 'tx_wscommerce_domain_model_productlink';

    public function __construct(private readonly ConnectionPool $connectionPool) {}

    /** @return array<string, mixed>|null */
    public function findByUid(int $uid, bool $onlyAvailable = true): ?array
    {
        $qb = $this->queryBuilder($onlyAvailable);
        $row = $qb->select('*')
            ->from(self::TABLE)
            ->where(
                $qb->expr()->eq('uid', $qb->createNamedParameter($uid, Connection::PARAM_INT)),
                $qb->expr()->in('sys_language_uid', [0, -1]),
            )
            ->executeQuery()
            ->fetchAssociative();
        return $row === false ? null : $row;
    }

    /** @return list<array<string, mixed>> variants of a configurable product, in sorting order */
    public function findChildren(int $parent, bool $onlyAvailable = true): array
    {
        $qb = $this->queryBuilder($onlyAvailable);
        return $qb->select('*')
            ->from(self::TABLE)
            ->where(
                $qb->expr()->eq('parent', $qb->createNamedParameter($parent, Connection::PARAM_INT)),
                $qb->expr()->in('sys_language_uid', [0, -1]),
            )
            ->orderBy('sorting')
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * Linked products (productlink) in link order; deleted or unavailable targets are skipped.
     *
     * @param 'related'|'upsell'|'crosssell'|'grouped' $linkType
     * @return list<array<string, mixed>> product rows plus "_link_qty" (default quantity of the link)
     */
    public function findLinked(int $product, string $linkType, bool $onlyAvailable = true): array
    {
        $qb = $this->queryBuilder($onlyAvailable);
        return $qb->select('p.*', 'l.default_qty AS _link_qty')
            ->from(self::LINK_TABLE, 'l')
            // restrictions (deleted/hidden/time) apply to both tables: a deleted link row is skipped as well
            ->join('l', self::TABLE, 'p', $qb->expr()->eq('p.uid', $qb->quoteIdentifier('l.linked_product')))
            ->where(
                $qb->expr()->eq('l.product', $qb->createNamedParameter($product, Connection::PARAM_INT)),
                $qb->expr()->eq('l.link_type', $qb->createNamedParameter($linkType)),
                $qb->expr()->in('p.sys_language_uid', [0, -1]),
            )
            ->orderBy('l.sorting')
            ->executeQuery()
            ->fetchAllAssociative();
    }

    private function queryBuilder(bool $onlyAvailable): \TYPO3\CMS\Core\Database\Query\QueryBuilder
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $restrictions = $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        if ($onlyAvailable) {
            $restrictions->add(new HiddenRestriction())->add(new StartTimeRestriction())->add(new EndTimeRestriction());
        }
        return $qb;
    }
}
