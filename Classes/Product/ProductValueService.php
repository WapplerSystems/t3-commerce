<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Product;

use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\SysLog\Action\Database as SystemLogDatabaseAction;
use TYPO3\CMS\Core\SysLog\Error as SystemLogErrorClassification;
use TYPO3\CMS\Core\SysLog\Type as SystemLogType;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use WapplerSystems\Commerce\Attribute\AttributeDefinitionRepository;
use WapplerSystems\Commerce\Attribute\AttributeSetRepository;
use WapplerSystems\Commerce\Product\Event\ProductValuesChangedEvent;
use WapplerSystems\Commerce\Product\Exception\ProductAccessDeniedException;
use WapplerSystems\Commerce\Product\Exception\ProductNotFoundException;
use WapplerSystems\Commerce\Value\Exception\InvalidValueException;
use WapplerSystems\Commerce\Value\Exception\ValueValidationFailedException;
use WapplerSystems\Commerce\Value\ValueHistoryRepository;
use WapplerSystems\Commerce\Value\ValueRepository;

/**
 * Entry point for changing attribute values from the backend module and the importer.
 * Does what the DataHandler would do for a TCA field, because the value tables bypass it:
 *
 * 1. product must exist (not deleted) and be a default-language record,
 * 2. access as for a DataHandler update: tables_modify, record internals (language, editlock), content-edit
 *    permission on the product's page (records on the root level: admins only), and access to the target language;
 *    refused in a workspace, the value tables are live-only,
 * 3. attribute rules: only attributes of the product's attribute set can get a value (removing is always allowed),
 *    required attributes cannot be emptied in language 0 — reported together with the type errors,
 * 4. one transaction: values + product tstamp + value history,
 * 5. after commit: page cache tag of the product flushed, sys_log entry, ProductValuesChangedEvent (reindex).
 */
final class ProductValueService
{
    public const PRODUCT_TABLE = 'tx_wscommerce_domain_model_product';

    public function __construct(
        private readonly ValueRepository $values,
        private readonly ValueHistoryRepository $history,
        private readonly AttributeDefinitionRepository $attributes,
        private readonly AttributeSetRepository $sets,
        private readonly ConnectionPool $connectionPool,
        private readonly CacheManager $cacheManager,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly Context $context,
    ) {}

    /**
     * @param array<int|string, mixed> $values attribute uid or code => value (see ValueRepository::save)
     * @param string $site store (site identifier) for store values, '' = general values
     * @return array<int, array{old: mixed, new: mixed}> changed attributes
     * @throws ProductNotFoundException|ProductAccessDeniedException|ValueValidationFailedException
     */
    public function save(int $product, array $values, int $language = 0, string $site = ''): array
    {
        $row = $this->loadProduct($product);
        $this->assertEditAccess($row, $language);

        $normalized = $this->values->normalize($values, $language, $site);
        $errors = $normalized->errors;
        $setAttributes = $this->sets->getAttributeUids((int)$row['attribute_set']);
        foreach ($normalized->values as $attributeUid => $value) {
            $attribute = $this->attributes->get($attributeUid);
            $empty = $value === null || $value === [];
            if (!$empty && !in_array($attributeUid, $setAttributes, true)) {
                $errors[$attribute->code] = InvalidValueException::create($attribute, 'not_in_set', 'attribute is not part of the product\'s attribute set');
            } elseif ($empty && $language === 0 && $site === '' && $attribute->isRequired && in_array($attributeUid, $setAttributes, true)) {
                $errors[$attribute->code] = InvalidValueException::create($attribute, 'required', 'value is required');
            }
        }
        if ($errors !== []) {
            throw new ValueValidationFailedException($errors);
        }

        $connection = $this->connectionPool->getConnectionForTable(self::PRODUCT_TABLE);
        $changes = $connection->transactional(function (Connection $connection) use ($product, $values, $language, $site): array {
            $changes = $this->values->save($product, $values, $language, $site);
            if ($changes !== []) {
                $connection->update(self::PRODUCT_TABLE, ['tstamp' => $this->now()], ['uid' => $product], [Connection::PARAM_INT, Connection::PARAM_INT]);
                $this->history->add($product, $language, $changes, $this->backendUser(), $site);
            }
            return $changes;
        });

        if ($changes !== []) {
            // the product's pages and the listings (swatches and values on the cards)
            $this->cacheManager->flushCachesInGroupByTags('pages', [self::PRODUCT_TABLE . '_' . $product, self::PRODUCT_TABLE]);
            $this->writeLog($row, $language, $changes);
            $this->eventDispatcher->dispatch(new ProductValuesChangedEvent($product, $language, $changes, $site));
        }
        return $changes;
    }

    /**
     * Required attributes of the product's set without a value in language 0, e.g. after the set was changed
     * or for imported products. For the module's completeness hint.
     *
     * @return list<int> attribute uids
     */
    public function findMissingRequired(int $product): array
    {
        $row = $this->loadProduct($product);
        $stored = $this->values->findForProduct($product);
        $definitions = $this->attributes->findAll();
        $missing = [];
        foreach ($this->sets->getAttributeUids((int)$row['attribute_set']) as $attributeUid) {
            $attribute = $definitions[$attributeUid] ?? null;
            if ($attribute?->isRequired && !isset($stored[$attributeUid])) {
                $missing[] = $attributeUid;
            }
        }
        return $missing;
    }

    /** @return array<string, mixed> */
    private function loadProduct(int $product): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::PRODUCT_TABLE);
        $qb->getRestrictions()->removeAll();
        $row = $qb->select('*')
            ->from(self::PRODUCT_TABLE)
            ->where($qb->expr()->eq('uid', $qb->createNamedParameter($product, Connection::PARAM_INT)))
            ->executeQuery()
            ->fetchAssociative();
        if ($row === false || (int)$row['deleted'] === 1) {
            throw new ProductNotFoundException(sprintf('Product %d does not exist', $product), 1765100010);
        }
        if ((int)$row['sys_language_uid'] > 0) {
            throw new \InvalidArgumentException(
                sprintf('Product %d is a translation; pass the default-language uid %d and the language instead', $product, (int)$row['l10n_parent']),
                1765100011
            );
        }
        return $row;
    }

    private function assertEditAccess(array $row, int $language): void
    {
        $user = $this->backendUser();
        if ($user === null) {
            throw new ProductAccessDeniedException('No backend user: attribute values can only be changed by a backend user (CLI: _cli_)', 1765100012);
        }
        if ($user->workspace !== 0) {
            throw new ProductAccessDeniedException('Attribute values are not workspace-aware and can only be changed in the live workspace', 1765100013);
        }
        // Same checks as the DataHandler for an update; checkRecordEditAccess() alone only covers record internals
        // (language, editlock, workspace), not table and page permissions.
        $uid = (int)$row['uid'];
        if (!$user->check('tables_modify', self::PRODUCT_TABLE)) {
            throw new ProductAccessDeniedException(sprintf('No modify access to table %s', self::PRODUCT_TABLE), 1765100016);
        }
        $result = $user->checkRecordEditAccess(self::PRODUCT_TABLE, $row);
        if (!$result->isAllowed) {
            throw new ProductAccessDeniedException(sprintf('No edit access to product %d: %s', $uid, $result->errorMessage), 1765100014);
        }
        $pid = (int)$row['pid'];
        $page = $pid > 0 ? BackendUtility::getRecord('pages', $pid, '*', '', false) : [];
        if (!is_array($page) || ($pid === 0 && !$user->isAdmin())) {
            throw new ProductAccessDeniedException(sprintf('Product %d is not on a page the user can edit', $uid), 1765100017);
        }
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([], [], $user);
        if (!$dataHandler->hasPagePermission(Permission::CONTENT_EDIT, $page)) {
            throw new ProductAccessDeniedException(sprintf('No content edit permission on page %d', $pid), 1765100018);
        }
        if (!$user->checkLanguageAccess($language)) {
            throw new ProductAccessDeniedException(sprintf('No access to language %d', $language), 1765100015);
        }
    }

    /** @param array<int, array{old: mixed, new: mixed}> $changes */
    private function writeLog(array $row, int $language, array $changes): void
    {
        $definitions = $this->attributes->findAll();
        $codes = array_map(static fn(int $uid) => $definitions[$uid]->code ?? (string)$uid, array_keys($changes));
        $this->backendUser()?->writelog(
            SystemLogType::DB,
            SystemLogDatabaseAction::UPDATE,
            SystemLogErrorClassification::MESSAGE,
            null,
            'Attribute values of product "{title}" ({table}:{uid}, language {language}) changed: {attributes}',
            ['title' => (string)$row['title'], 'table' => self::PRODUCT_TABLE, 'uid' => (int)$row['uid'], 'language' => $language, 'attributes' => implode(', ', $codes)],
            self::PRODUCT_TABLE,
            (int)$row['uid'],
            null,
            (int)$row['pid'],
        );
    }

    private function now(): int
    {
        return (int)$this->context->getPropertyFromAspect('date', 'timestamp');
    }

    private function backendUser(): ?BackendUserAuthentication
    {
        $user = $GLOBALS['BE_USER'] ?? null;
        return $user instanceof BackendUserAuthentication && is_array($user->user) ? $user : null;
    }
}
