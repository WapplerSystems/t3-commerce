<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Pricing\EventListener;

use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Frontend\Event\ModifyCacheLifetimeForPageEvent;

/**
 * A special price starts or ends at a set time, a product enters or leaves the range (start / end time): cached pages
 * with prices and listings must not outlive the next such time. Only times in the future count, so without periods
 * nothing changes. Computed once per request (the event fires for every cached element of a page).
 */
#[AsEventListener(identifier: 'ws-commerce/limit-cache-lifetime-by-special-prices')]
final class LimitCacheLifetimeBySpecialPrices
{
    private const TABLE = 'tx_wscommerce_domain_model_product';

    /** @var array<int, int> now => next time, 0 = none (once per request: the event fires per cached element) */
    private array $next = [];

    public function __construct(private readonly ConnectionPool $connectionPool) {}

    public function __invoke(ModifyCacheLifetimeForPageEvent $event): void
    {
        $now = (int)$event->getContext()->getPropertyFromAspect('date', 'timestamp');
        // 0 = nothing ahead (a null would make ??= ask again on every call)
        $next = $this->next[$now] ??= $this->nextChange($now) ?? 0;
        if ($next > $now) {
            $event->setCacheLifetime(max(1, min($event->getCacheLifetime(), $next - $now)));
        }
    }

    private function nextChange(int $now): ?int
    {
        $next = null;
        foreach (['special_from', 'special_to', 'starttime', 'endtime'] as $field) {
            $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
            $qb->getRestrictions()->removeAll();
            $value = $qb->selectLiteral('MIN(' . $qb->quoteIdentifier($field) . ')')
                ->from(self::TABLE)
                ->where($qb->expr()->eq('deleted', 0), $qb->expr()->gt($field, $now))
                ->executeQuery()->fetchOne();
            if ($value !== null && $value !== false && (int)$value > $now) {
                $next = $next === null ? (int)$value : min($next, (int)$value);
            }
        }
        return $next;
    }
}
