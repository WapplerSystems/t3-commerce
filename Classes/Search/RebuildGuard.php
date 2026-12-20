<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Search;

use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use TYPO3\CMS\Core\Locking\Exception\LockAcquireWouldBlockException;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Locking\LockingStrategyInterface;
use TYPO3\CMS\Core\Registry;

/**
 * One full rebuild per site at a time. Two rebuilds at once (an editor saves a category while the nightly rebuild or
 * a second save runs – without queue routing each runs inside its own request) both drop and fill "<index>_next" and
 * fail with "index not found", or swap a half-filled index live.
 *
 * - run(): takes an exclusive, non-blocking lock (works across CLI and web requests). If a rebuild already runs, it
 *   only marks the site as changed and returns – the running rebuild sees the mark and builds once more, so the
 *   changes that came in meanwhile are not lost and nobody waits minutes for the lock.
 * - noteChange(): for single-product updates while a rebuild runs: they go into the live index, which the rebuild is
 *   about to replace – so they mark the site as changed too.
 */
#[Autoconfigure(public: true)]
final readonly class RebuildGuard
{
    private const NAMESPACE = 'ws_commerce.search';
    /** more rounds than this mean changes arrive faster than a rebuild takes – the next trigger catches up */
    private const MAX_ROUNDS = 3;
    /** a running mark older than this is left over from a crashed rebuild */
    private const STALE_SECONDS = 7200;

    public function __construct(private LockFactory $lockFactory, private Registry $registry) {}

    /**
     * @param callable(): int $build one full rebuild of the site, returns documents written
     * @return int|null documents written, null when another rebuild runs (the site is marked for it)
     */
    public function run(string $site, callable $build): ?int
    {
        $capabilities = LockingStrategyInterface::LOCK_CAPABILITY_EXCLUSIVE | LockingStrategyInterface::LOCK_CAPABILITY_NOBLOCK;
        $lock = $this->lockFactory->createLocker('wscommerce-search-rebuild-' . $site, $capabilities);
        try {
            $acquired = $lock->acquire($capabilities);
        } catch (LockAcquireWouldBlockException) {
            $acquired = false;
        }
        if (!$acquired) {
            $this->registry->set(self::NAMESPACE, 'changed.' . $site, 1);
            return null;
        }
        $written = 0;
        try {
            $round = 0;
            do {
                // cleared before building: a change during this round marks it again
                $this->registry->set(self::NAMESPACE, 'changed.' . $site, 0);
                $this->registry->set(self::NAMESPACE, 'running.' . $site, time());
                $written = $build();
            } while (++$round < self::MAX_ROUNDS && $this->registry->get(self::NAMESPACE, 'changed.' . $site, 0) === 1);
        } finally {
            $this->registry->remove(self::NAMESPACE, 'running.' . $site);
            $lock->release();
        }
        return $written;
    }

    /** A change written to the live index: if a rebuild of the site runs, it has to build once more. */
    public function noteChange(string $site): void
    {
        $running = (int)$this->registry->get(self::NAMESPACE, 'running.' . $site, 0);
        if ($running > 0 && $running > time() - self::STALE_SECONDS) {
            $this->registry->set(self::NAMESPACE, 'changed.' . $site, 1);
        }
    }

    public function isMarked(string $site): bool
    {
        return $this->registry->get(self::NAMESPACE, 'changed.' . $site, 0) === 1;
    }
}
