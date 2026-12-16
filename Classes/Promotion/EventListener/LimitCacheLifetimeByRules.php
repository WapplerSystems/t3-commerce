<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Promotion\EventListener;

use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Frontend\Event\ModifyCacheLifetimeForPageEvent;
use WapplerSystems\Commerce\Promotion\PriceRuleRepository;

/**
 * Cached pages show prices that a catalog rule changes when it starts or ends. Saving a rule flushes the pages via the
 * cache tag; for the start/end times the page cache must not outlive the next one. Only rules with a time in the
 * future count, so without timed rules nothing changes.
 */
#[AsEventListener(identifier: 'ws-commerce/limit-cache-lifetime-by-rules')]
final class LimitCacheLifetimeByRules
{
    /** @var array<int, int|false|null> now => next time (once per request: the event fires per cached element) */
    private array $next = [];

    public function __construct(private readonly ConnectionPool $connectionPool) {}

    public function __invoke(ModifyCacheLifetimeForPageEvent $event): void
    {
        $now = (int)$event->getContext()->getPropertyFromAspect('date', 'timestamp');
        if (array_key_exists($now, $this->next)) {
            $next = $this->next[$now];
            if ($next !== null && $next !== false && (int)$next > $now) {
                $event->setCacheLifetime(max(1, min($event->getCacheLifetime(), (int)$next - $now)));
            }
            return;
        }
        $qb = $this->connectionPool->getQueryBuilderForTable(PriceRuleRepository::TABLE);
        $qb->getRestrictions()->removeAll();
        $next = $qb->selectLiteral(
            'MIN(CASE WHEN ' . $qb->quoteIdentifier('starttime') . ' > ' . $now . ' THEN ' . $qb->quoteIdentifier('starttime')
            . ' WHEN ' . $qb->quoteIdentifier('endtime') . ' > ' . $now . ' THEN ' . $qb->quoteIdentifier('endtime') . ' END)'
        )
            ->from(PriceRuleRepository::TABLE)
            ->where(
                $qb->expr()->eq('deleted', 0),
                $qb->expr()->eq('hidden', 0),
                $qb->expr()->eq('rule_type', $qb->createNamedParameter('catalog')),
            )
            ->executeQuery()
            ->fetchOne();
        $this->next[$now] = $next;
        if ($next !== null && $next !== false && (int)$next > $now) {
            $event->setCacheLifetime(max(1, min($event->getCacheLifetime(), (int)$next - $now)));
        }
    }
}
