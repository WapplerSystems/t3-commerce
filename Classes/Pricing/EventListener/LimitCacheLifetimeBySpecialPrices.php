<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Pricing\EventListener;

use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Frontend\Event\ModifyCacheLifetimeForPageEvent;

/**
 * A special price starts or ends at a set time: cached pages with prices must not outlive the next such time. Only
 * products with a special price and a time in the future count, so without periods nothing changes.
 */
#[AsEventListener(identifier: 'ws-commerce/limit-cache-lifetime-by-special-prices')]
final readonly class LimitCacheLifetimeBySpecialPrices
{
    private const TABLE = 'tx_wscommerce_domain_model_product';

    public function __construct(private ConnectionPool $connectionPool) {}

    public function __invoke(ModifyCacheLifetimeForPageEvent $event): void
    {
        $now = (int)$event->getContext()->getPropertyFromAspect('date', 'timestamp');
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $qb->getRestrictions()->removeAll();
        $from = $qb->quoteIdentifier('special_from');
        $to = $qb->quoteIdentifier('special_to');
        $next = $qb->selectLiteral("MIN(CASE WHEN $from > $now THEN $from WHEN $to > $now THEN $to END)")
            ->from(self::TABLE)
            ->where($qb->expr()->eq('deleted', 0), $qb->expr()->or($qb->expr()->gt('special_from', $now), $qb->expr()->gt('special_to', $now)))
            ->executeQuery()
            ->fetchOne();
        if ($next !== null && $next !== false && (int)$next > $now) {
            $event->setCacheLifetime(max(1, min($event->getCacheLifetime(), (int)$next - $now)));
        }
    }
}
