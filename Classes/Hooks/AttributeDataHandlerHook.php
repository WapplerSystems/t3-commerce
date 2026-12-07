<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Hooks;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\SysLog\Action\Database as SystemLogDatabaseAction;
use TYPO3\CMS\Core\SysLog\Error as SystemLogErrorClassification;
use TYPO3\CMS\Core\Utility\MathUtility;
use WapplerSystems\Commerce\Attribute\AttributeDefinitionRepository;
use WapplerSystems\Commerce\Attribute\AttributeSetRepository;
use WapplerSystems\Commerce\Attribute\BackendType;

/**
 * Rules for attribute records that TCA cannot express:
 *
 * - The code is unique among default-language attributes. TCA eval=unique would collide with the translations
 *   (code is l10n_mode=exclude, so translations carry the same code). A new attribute with a taken code gets a
 *   numbered suffix like eval=unique does; changing an existing code to a taken one is refused.
 * - frontend_input cannot change to an input with another storage type (e.g. text → number) while products have
 *   values: the values would stay in the old value table and become invisible. Same for multiselect → select
 *   while a product has more than one option chosen.
 *
 * Refused changes are reported as error messages in the backend; the rest of the record is saved.
 */
final class AttributeDataHandlerHook
{
    private const TABLE = AttributeDefinitionRepository::TABLE;
    private const CACHE_TABLES = [
        AttributeDefinitionRepository::TABLE,
        AttributeDefinitionRepository::OPTION_TABLE,
        AttributeSetRepository::SET_TABLE,
        AttributeSetRepository::GROUP_TABLE,
    ];

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly AttributeDefinitionRepository $attributes,
        private readonly AttributeSetRepository $sets,
    ) {}

    /** Runs after TCA evaluation (code is already trimmed and lowercased), before the database write. */
    public function processDatamap_postProcessFieldArray(string $status, string $table, int|string $id, array &$fieldArray, DataHandler $dataHandler): void
    {
        if ($table !== self::TABLE) {
            return;
        }
        $uid = MathUtility::canBeInterpretedAsInteger($id) ? (int)$id : 0;
        $current = $uid > 0 ? $this->loadAttribute($uid) : null;
        $language = (int)($fieldArray['sys_language_uid'] ?? $current['sys_language_uid'] ?? 0);
        if ($language > 0) {
            return;
        }

        if (isset($fieldArray['code']) && $this->codeExists((string)$fieldArray['code'], $uid)) {
            if ($status === 'new') {
                $requested = (string)$fieldArray['code'];
                $fieldArray['code'] = $this->freeCode($requested);
                $this->error($dataHandler, $uid, 'Attribute code "{requested}" is already in use, the new attribute was saved as "{code}".', ['requested' => $requested, 'code' => $fieldArray['code']]);
            } else {
                $this->error($dataHandler, $uid, 'Attribute code "{code}" is already in use, the code was not changed.', ['code' => $fieldArray['code']]);
                unset($fieldArray['code']);
            }
        }

        if ($status === 'update' && $current !== null && isset($fieldArray['frontend_input'])
            && $fieldArray['frontend_input'] !== $current['frontend_input']
            && ($reason = $this->typeChangeBlocker($uid, (string)$current['frontend_input'], (string)$fieldArray['frontend_input'])) !== null
        ) {
            $this->error($dataHandler, $uid, 'The input type of attribute "{code}" was not changed: {reason}', ['code' => $current['code'], 'reason' => $reason]);
            unset($fieldArray['frontend_input']);
        }
    }

    /** Attribute or set records changed: drop the per-request caches so later code in this request sees the change. */
    public function processDatamap_afterAllOperations(DataHandler $dataHandler): void
    {
        if (array_intersect(self::CACHE_TABLES, array_keys($dataHandler->datamap)) !== []) {
            $this->attributes->reset();
            $this->sets->reset();
        }
    }

    private function typeChangeBlocker(int $uid, string $from, string $to): ?string
    {
        try {
            $fromType = BackendType::fromFrontendInput($from);
            $toType = BackendType::fromFrontendInput($to);
        } catch (\UnexpectedValueException) {
            return null;
        }
        if ($fromType !== $toType) {
            $count = $this->countValues($fromType, $uid);
            return $count > 0 ? sprintf('%d stored values would become invisible. Remove them first or create a new attribute.', $count) : null;
        }
        if ($from === 'multiselect' && $to === 'select') {
            $qb = $this->queryBuilder(BackendType::Option->table());
            $products = $qb->select('product')
                ->from(BackendType::Option->table())
                ->where($qb->expr()->eq('attribute', $qb->createNamedParameter($uid, Connection::PARAM_INT)))
                ->groupBy('product')
                ->having('COUNT(*) > 1')
                ->executeQuery()
                ->fetchFirstColumn();
            return $products !== [] ? sprintf('%d products have more than one option chosen.', count($products)) : null;
        }
        return null;
    }

    private function countValues(BackendType $type, int $attribute): int
    {
        $qb = $this->queryBuilder($type->table());
        return (int)$qb->count('*')
            ->from($type->table())
            ->where($qb->expr()->eq('attribute', $qb->createNamedParameter($attribute, Connection::PARAM_INT)))
            ->executeQuery()
            ->fetchOne();
    }

    private function codeExists(string $code, int $exceptUid): bool
    {
        $qb = $this->queryBuilder(self::TABLE);
        return (bool)$qb->count('uid')
            ->from(self::TABLE)
            ->where(
                $qb->expr()->eq('code', $qb->createNamedParameter($code)),
                $qb->expr()->eq('deleted', 0),
                $qb->expr()->in('sys_language_uid', [0, -1]),
                $qb->expr()->neq('uid', $qb->createNamedParameter($exceptUid, Connection::PARAM_INT)),
            )
            ->executeQuery()
            ->fetchOne();
    }

    private function freeCode(string $code): string
    {
        $base = substr($code, 0, 60);
        for ($i = 1; ; $i++) {
            $candidate = $base . '_' . $i;
            if (!$this->codeExists($candidate, 0)) {
                return $candidate;
            }
        }
    }

    /** @return array<string, mixed>|null */
    private function loadAttribute(int $uid): ?array
    {
        $qb = $this->queryBuilder(self::TABLE);
        $row = $qb->select('uid', 'code', 'frontend_input', 'sys_language_uid')
            ->from(self::TABLE)
            ->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid, Connection::PARAM_INT)))
            ->executeQuery()
            ->fetchAssociative();
        return $row === false ? null : $row;
    }

    private function error(DataHandler $dataHandler, int $uid, string $message, array $data): void
    {
        $dataHandler->log(self::TABLE, $uid, SystemLogDatabaseAction::UPDATE, null, SystemLogErrorClassification::USER_ERROR, $message, null, $data);
    }

    private function queryBuilder(string $table): \TYPO3\CMS\Core\Database\Query\QueryBuilder
    {
        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll();
        return $qb;
    }
}
