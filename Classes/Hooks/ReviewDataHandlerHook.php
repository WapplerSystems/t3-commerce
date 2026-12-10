<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Hooks;

use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use WapplerSystems\Commerce\Review\ReviewRepository;

/**
 * Reviews moderated in the backend (approve = un-hide, edit, delete, restore): average and count on the product and
 * its cached pages follow at once.
 */
final readonly class ReviewDataHandlerHook
{
    public function __construct(
        private ReviewRepository $reviews,
        private ConnectionPool $connectionPool,
    ) {}

    public function processDatamap_afterDatabaseOperations(string $status, string $table, mixed $id, array $fields, DataHandler $dataHandler): void
    {
        if ($table !== ReviewRepository::TABLE) {
            return;
        }
        $uid = is_numeric($id) ? (int)$id : (int)($dataHandler->substNEWwithIDs[$id] ?? 0);
        $this->recalculateFor($uid);
    }

    public function processCmdmap_postProcess(string $command, string $table, mixed $id, mixed $value, DataHandler $dataHandler): void
    {
        if ($table === ReviewRepository::TABLE && in_array($command, ['delete', 'undelete', 'move'], true)) {
            $this->recalculateFor((int)$id);
        }
    }

    private function recalculateFor(int $review): void
    {
        if ($review <= 0) {
            return;
        }
        // also for deleted and hidden rows (Connection::select() would leave them out): the product must lose the review
        $qb = $this->connectionPool->getQueryBuilderForTable(ReviewRepository::TABLE);
        $qb->getRestrictions()->removeAll();
        $product = (int)$qb->select('product')->from(ReviewRepository::TABLE)
            ->where($qb->expr()->eq('uid', $qb->createNamedParameter($review, \TYPO3\CMS\Core\Database\Connection::PARAM_INT)))
            ->executeQuery()->fetchOne();
        if ($product > 0) {
            $this->reviews->recalculate($product);
        }
    }
}
