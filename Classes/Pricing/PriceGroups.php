<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Pricing;

use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use WapplerSystems\Commerce\Pricing\Event\CollectPriceGroupsEvent;
use WapplerSystems\Commerce\Promotion\PriceRuleRepository;

/**
 * Customer groups with prices of their own (tier prices or catalog rules for the group); 0 = guests and all other
 * groups. Indexes (price index, search) store one price per group of this list.
 */
final readonly class PriceGroups
{
    public function __construct(private ConnectionPool $connectionPool, private EventDispatcherInterface $eventDispatcher) {}

    /** @return list<int> sorted, always with 0 */
    public function all(): array
    {
        $groups = [0];
        $qb = $this->connectionPool->getQueryBuilderForTable('tx_wscommerce_domain_model_tierprice');
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        foreach ($qb->selectLiteral('DISTINCT ' . $qb->quoteIdentifier('customer_group'))->from('tx_wscommerce_domain_model_tierprice')
            ->where($qb->expr()->gt('customer_group', 0))->executeQuery()->fetchFirstColumn() as $group) {
            $groups[] = (int)$group;
        }
        $qb = $this->connectionPool->getQueryBuilderForTable(PriceRuleRepository::TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        foreach ($qb->select('customer_groups')->from(PriceRuleRepository::TABLE)
            ->where($qb->expr()->eq('rule_type', $qb->createNamedParameter('catalog')), $qb->expr()->neq('customer_groups', $qb->createNamedParameter('')))
            ->executeQuery()->fetchFirstColumn() as $csv) {
            foreach (GeneralUtility::intExplode(',', (string)$csv, true) as $group) {
                if ($group > 0) {
                    $groups[] = $group;
                }
            }
        }
        $groups = $this->eventDispatcher->dispatch(new CollectPriceGroupsEvent(array_values(array_unique($groups))))->getGroups();
        sort($groups);
        return $groups;
    }
}
