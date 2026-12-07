<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Hooks;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use WapplerSystems\Commerce\Attribute\AttributeDefinitionRepository;
use WapplerSystems\Commerce\Value\ValueRepository;

/**
 * Keeps the EAV value tables in step with DataHandler commands (no foreign keys in the schema):
 * - copy of a product (also as part of a page copy) copies its values,
 * - HARD delete of a product, attribute or option removes the values. A soft delete keeps them,
 *   so restoring the record restores its values too.
 * Hard deletes outside the DataHandler are caught by `wscommerce:values:cleanup`.
 */
final class DataHandlerValueHook
{
    private const PRODUCT_TABLE = 'tx_wscommerce_domain_model_product';

    private const VALUE_OWNERS = [
        self::PRODUCT_TABLE => 'deleteForProduct',
        AttributeDefinitionRepository::TABLE => 'deleteForAttribute',
        AttributeDefinitionRepository::OPTION_TABLE => 'deleteForOption',
    ];

    public function __construct(
        private readonly ValueRepository $values,
        private readonly AttributeDefinitionRepository $attributes,
        private readonly ConnectionPool $connectionPool,
    ) {}

    public function processCmdmap_postProcess(string $command, string $table, int|string $id, mixed $value, DataHandler $dataHandler): void
    {
        if ($command !== 'delete' || !isset(self::VALUE_OWNERS[$table]) || $this->recordExists($table, (int)$id)) {
            return;
        }
        $this->values->{self::VALUE_OWNERS[$table]}((int)$id);
        $this->attributes->reset();
    }

    public function processCmdmap_afterFinish(DataHandler $dataHandler): void
    {
        foreach ($dataHandler->copyMappingArray_merged[self::PRODUCT_TABLE] ?? [] as $source => $target) {
            if ((int)$target > 0) {
                $this->values->copyProduct((int)$source, (int)$target);
            }
        }
        if (isset($dataHandler->copyMappingArray_merged[AttributeDefinitionRepository::TABLE])
            || isset($dataHandler->copyMappingArray_merged[AttributeDefinitionRepository::OPTION_TABLE])) {
            $this->attributes->reset();
        }
    }

    /** Also true for soft-deleted rows (deleted = 1). */
    private function recordExists(string $table, int $uid): bool
    {
        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll();
        return (bool)$qb->count('uid')
            ->from($table)
            ->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid, Connection::PARAM_INT)))
            ->executeQuery()
            ->fetchOne();
    }
}
