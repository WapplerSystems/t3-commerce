<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Hooks;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use WapplerSystems\Commerce\Product\ProductRowRepository;

/**
 * Variants belong to their configurable product (field parent, a group relation, not inline): deleting the product
 * deletes its variants in the same DataHandler run – from the product module, the list module or the form alike.
 * Otherwise they would stay behind as orphans that no list shows. Same permissions, history and hooks as the parent.
 */
final readonly class VariantDeleteHook
{
    private const TABLE = ProductRowRepository::TABLE;

    public function __construct(private ConnectionPool $connectionPool) {}

    public function processCmdmap_postProcess(string $command, string $table, int|string $id, mixed $value, DataHandler $dataHandler): void
    {
        if ($command !== 'delete' || $table !== self::TABLE || (int)$id <= 0) {
            return;
        }
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $qb->getRestrictions()->removeAll();
        $variants = $qb->select('uid')->from(self::TABLE)
            ->where(
                $qb->expr()->eq('parent', $qb->createNamedParameter((int)$id, Connection::PARAM_INT)),
                $qb->expr()->eq('deleted', 0),
            )
            ->executeQuery()->fetchFirstColumn();
        foreach ($variants as $variant) {
            $dataHandler->deleteAction(self::TABLE, (int)$variant);
        }
    }
}
