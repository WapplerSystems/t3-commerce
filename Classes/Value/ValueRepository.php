<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Value;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use WapplerSystems\Commerce\Attribute\AttributeDefinition;
use WapplerSystems\Commerce\Attribute\AttributeDefinitionRepository;
use WapplerSystems\Commerce\Attribute\BackendType;
use WapplerSystems\Commerce\Attribute\Exception\UnknownAttributeException;
use WapplerSystems\Commerce\Value\Exception\InvalidValueException;
use WapplerSystems\Commerce\Value\Exception\ValueValidationFailedException;

/**
 * Reads and writes the EAV attribute values of products (tables tx_wscommerce_product_value_*).
 *
 * - $product is always the uid of the DEFAULT-language product record. Translations do not get own
 *   value rows keyed by their uid; per-language values are rows with language > 0 instead.
 * - Reading language L returns, per attribute, the row of L if the attribute is translatable, else language 0.
 * - Store values (attributes with "value per store"): rows with site = <site identifier>. Reading in store S and
 *   language L takes the first of (S, L), ('', L), (S, 0), ('', 0) – the language first, so a translation beats a
 *   store value in another language; options: the store's selection if it has one, else the general one. Without a
 *   store argument, the current store of the context is used (frontend, indexer); backend and CLI have none.
 * - The value tables bypass the DataHandler: no workspaces, no sys_history, no permission check.
 *   Callers (backend module, importer) check access on the product record and log the returned changes.
 * - Every save() runs in one transaction. Inside an outer transaction (e.g. DataHandler + values together)
 *   it becomes a savepoint, so the caller can roll back both.
 */
final class ValueRepository
{
    private const CHUNK_SIZE = 1000;

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly AttributeDefinitionRepository $attributes,
        private readonly ValueNormalizer $normalizer,
        private readonly ?\TYPO3\CMS\Core\Context\Context $context = null,
    ) {}

    /** @return array<int, mixed> attribute uid => value in read form (see ValueNormalizer); only attributes with a value */
    public function findForProduct(int $product, int $language = 0, ?string $site = null): array
    {
        return $this->findForProducts([$product], $language, $site)[$product] ?? [];
    }

    /**
     * Bulk read for listings and the search indexer.
     *
     * @param list<int> $products
     * @return array<int, array<int, mixed>> product uid => attribute uid => value; products without values are missing
     */
    public function findForProducts(array $products, int $language = 0, ?string $site = null): array
    {
        $stored = $this->loadStored($products, $language, $site ?? \WapplerSystems\Commerce\Store\StoreScope::site($this->context ?? \TYPO3\CMS\Core\Utility\GeneralUtility::makeInstance(\TYPO3\CMS\Core\Context\Context::class)));
        $definitions = $this->attributes->findAll();
        $result = [];
        foreach ($stored as $product => $values) {
            foreach ($values as $attributeUid => $value) {
                $result[$product][$attributeUid] = $this->normalizer->hydrate($definitions[$attributeUid], $value);
            }
        }
        return $result;
    }

    /**
     * Values stored for exactly this language and store, without any fallback (editing forms: what is overridden
     * here). Option attributes only have language 0.
     *
     * @return array<int, mixed> attribute uid => read form
     */
    public function findExact(int $product, int $language = 0, string $site = ''): array
    {
        $definitions = $this->attributes->findAll();
        $result = [];
        foreach (BackendType::cases() as $type) {
            if ($type === BackendType::Option && $language !== 0) {
                continue;
            }
            $qb = $this->queryBuilder($type->table());
            $qb->from($type->table())->where(
                $qb->expr()->eq('product', $qb->createNamedParameter($product, Connection::PARAM_INT)),
                $qb->expr()->eq('site', $qb->createNamedParameter($site)),
            );
            if ($type === BackendType::Option) {
                $stored = [];
                foreach ($qb->select('attribute', 'option_uid')->orderBy('sorting')->addOrderBy('value_id')->executeQuery()->fetchAllAssociative() as $row) {
                    $stored[(int)$row['attribute']][] = (int)$row['option_uid'];
                }
                foreach ($stored as $attributeUid => $options) {
                    if (isset($definitions[$attributeUid]) && $definitions[$attributeUid]->backendType === $type) {
                        $result[$attributeUid] = $this->normalizer->hydrate($definitions[$attributeUid], $options);
                    }
                }
                continue;
            }
            $qb->andWhere($qb->expr()->eq('language', $qb->createNamedParameter($language, Connection::PARAM_INT)));
            foreach ($qb->select('attribute', 'value')->executeQuery()->fetchAllAssociative() as $row) {
                $attribute = $definitions[(int)$row['attribute']] ?? null;
                if ($attribute?->backendType === $type) {
                    $value = $this->normalizer->fromDatabase($attribute, $row['value']);
                    if ($value !== null) {
                        $result[$attribute->uid] = $this->normalizer->hydrate($attribute, $value);
                    }
                }
            }
        }
        return $result;
    }

    /**
     * Patch semantics: only the given attributes are touched. null / '' / [] removes a value; in a language > 0
     * this removes the translation, and reading falls back to language 0 again. With $site, the values of that store
     * are written (only attributes with "value per store"); removing one falls back to the general value.
     *
     * @param array<int|string, mixed> $values attribute uid or code => value
     * @return array<int, array{old: mixed, new: mixed}> changed attributes (uid => read-form values), for log and reindex
     * @throws ValueValidationFailedException nothing is written if any value is invalid
     */
    public function save(int $product, array $values, int $language = 0, string $site = ''): array
    {
        if ($product <= 0 || $language < 0) {
            throw new \InvalidArgumentException('Product uid must be > 0 and language >= 0', 1765100005);
        }

        $normalized = $this->normalize($values, $language, $site);
        if ($normalized->errors !== []) {
            throw new ValueValidationFailedException($normalized->errors);
        }
        $normalized = $normalized->values;
        if ($normalized === []) {
            return [];
        }

        $byType = [];
        foreach ($normalized as $attributeUid => $value) {
            $byType[$this->attributes->get($attributeUid)->backendType->value][$attributeUid] = $value;
        }

        return $this->connection()->transactional(function (Connection $connection) use ($product, $language, $site, $byType): array {
            $changes = [];
            foreach ($byType as $type => $typeValues) {
                $type = BackendType::from($type);
                $changes += $type === BackendType::Option
                    ? $this->writeOptions($connection, $product, $site, $typeValues)
                    : $this->writeScalars($connection, $type, $product, $language, $site, $typeValues);
            }
            return $changes;
        });
    }

    /**
     * Validates and converts values to storage form without writing. Used by save() and by callers that add
     * their own rules (attribute set, required) and want to report all errors together.
     *
     * @param array<int|string, mixed> $values attribute uid or code => value
     */
    public function normalize(array $values, int $language = 0, string $site = ''): NormalizedValues
    {
        $normalized = [];
        $errors = [];
        foreach ($values as $key => $value) {
            try {
                $attribute = $this->attributes->get($key);
                if (!$attribute->acceptsLanguage($language)) {
                    throw InvalidValueException::create($attribute, 'not_translatable', sprintf('attribute is not translatable, language %d not allowed', $language));
                }
                if (!$attribute->acceptsSite($site)) {
                    throw InvalidValueException::create($attribute, 'not_site_scoped', sprintf('attribute has no value per store, store "%s" not allowed', $site));
                }
                $normalized[$attribute->uid] = $this->normalizer->normalize($attribute, $value);
            } catch (InvalidValueException $e) {
                $errors[$e->attributeCode] = $e;
            } catch (UnknownAttributeException) {
                $errors[(string)$key] = new InvalidValueException((string)$key, 'unknown_attribute', 'unknown attribute');
            }
        }
        return new NormalizedValues($normalized, $errors);
    }

    /** Removes all values of a product in all languages (hard delete of the product). */
    public function deleteForProduct(int $product): int
    {
        return $this->deleteWhere('product', $product);
    }

    /** Removes all values of an attribute (hard delete of the attribute). */
    public function deleteForAttribute(int $attribute): int
    {
        return $this->deleteWhere('attribute', $attribute);
    }

    /** Removes an option from every product that has it chosen (hard delete of the option). */
    public function deleteForOption(int $option): int
    {
        return $this->connection()->delete(BackendType::Option->table(), ['option_uid' => $option], [Connection::PARAM_INT]);
    }

    /** Replaces the values of $target with a copy of all values of $source (all languages and stores). */
    public function copyProduct(int $source, int $target): void
    {
        if ($source <= 0 || $target <= 0 || $source === $target) {
            throw new \InvalidArgumentException('Source and target must be different product uids > 0', 1765100006);
        }
        $this->connection()->transactional(function (Connection $connection) use ($source, $target): void {
            foreach (BackendType::cases() as $type) {
                $table = $type->table();
                $connection->delete($table, ['product' => $target], [Connection::PARAM_INT]);
                $columns = $type === BackendType::Option ? ['attribute', 'site', 'option_uid', 'sorting'] : ['attribute', 'site', 'language', 'value'];
                $qb = $this->queryBuilder($table);
                $rows = $qb->select(...$columns)
                    ->from($table)
                    ->where($qb->expr()->eq('product', $qb->createNamedParameter($source, Connection::PARAM_INT)))
                    ->executeQuery()
                    ->fetchAllAssociative();
                foreach ($rows as $row) {
                    $connection->insert($table, ['product' => $target] + $row);
                }
            }
        });
    }

    /**
     * Value rows whose product, attribute or option record no longer exists at all (hard-deleted outside the
     * DataHandler hook, e.g. by SQL or a recycler purge). Soft-deleted records keep their values for restore.
     *
     * @return array<string, int> "table.column" => number of rows (deleted, or found when $dryRun)
     */
    public function removeOrphans(bool $dryRun = false): array
    {
        $references = [
            'product' => 'tx_wscommerce_domain_model_product',
            'attribute' => AttributeDefinitionRepository::TABLE,
        ];
        $result = [];
        foreach (BackendType::cases() as $type) {
            $checks = $references;
            if ($type === BackendType::Option) {
                $checks['option_uid'] = AttributeDefinitionRepository::OPTION_TABLE;
            }
            foreach ($checks as $column => $referencedTable) {
                $sub = $this->queryBuilder($referencedTable);
                $sub->select('uid')->from($referencedTable);
                $qb = $this->queryBuilder($type->table());
                $condition = $qb->expr()->notIn($column, $sub->getSQL());
                $result[$type->table() . '.' . $column] = $dryRun
                    ? (int)$qb->count('*')->from($type->table())->where($condition)->executeQuery()->fetchOne()
                    : $qb->delete($type->table())->where($condition)->executeStatement();
            }
        }
        return $result;
    }

    /**
     * @param array<int, string|int|null> $values attribute uid => storage form
     * @return array<int, array{old: mixed, new: mixed}>
     */
    private function writeScalars(Connection $connection, BackendType $type, int $product, int $language, string $site, array $values): array
    {
        $table = $type->table();
        $qb = $this->queryBuilder($table);
        $qb->select('value_id', 'attribute', 'value')
            ->from($table)
            ->where(
                $qb->expr()->eq('product', $qb->createNamedParameter($product, Connection::PARAM_INT)),
                $qb->expr()->eq('language', $qb->createNamedParameter($language, Connection::PARAM_INT)),
                $qb->expr()->eq('site', $qb->createNamedParameter($site)),
                $qb->expr()->in('attribute', $qb->createNamedParameter(array_keys($values), ArrayParameterType::INTEGER)),
            );
        $this->lockRows($qb);
        $existing = [];
        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $existing[(int)$row['attribute']] = $row;
        }

        $parameterType = $type === BackendType::Int ? ParameterType::INTEGER : ParameterType::STRING;
        $changes = [];
        foreach ($values as $attributeUid => $new) {
            $attribute = $this->attributes->get($attributeUid);
            $row = $existing[$attributeUid] ?? null;
            $old = $row === null ? null : $this->normalizer->fromDatabase($attribute, $row['value']);
            if ($old === $new) {
                continue;
            }
            if ($new === null) {
                $connection->delete($table, ['value_id' => (int)$row['value_id']], [Connection::PARAM_INT]);
            } elseif ($row === null) {
                $connection->insert(
                    $table,
                    ['product' => $product, 'attribute' => $attributeUid, 'language' => $language, 'site' => $site, 'value' => $new],
                    [Connection::PARAM_INT, Connection::PARAM_INT, Connection::PARAM_INT, Connection::PARAM_STR, $parameterType]
                );
            } else {
                $connection->update($table, ['value' => $new], ['value_id' => (int)$row['value_id']], [$parameterType, Connection::PARAM_INT]);
            }
            $changes[$attributeUid] = $this->change($attribute, $old, $new);
        }
        return $changes;
    }

    /**
     * @param array<int, list<int>> $values attribute uid => chosen option uids in order
     * @return array<int, array{old: mixed, new: mixed}>
     */
    private function writeOptions(Connection $connection, int $product, string $site, array $values): array
    {
        $table = BackendType::Option->table();
        $qb = $this->queryBuilder($table);
        $qb->select('value_id', 'attribute', 'option_uid', 'sorting')
            ->from($table)
            ->where(
                $qb->expr()->eq('product', $qb->createNamedParameter($product, Connection::PARAM_INT)),
                $qb->expr()->eq('site', $qb->createNamedParameter($site)),
                $qb->expr()->in('attribute', $qb->createNamedParameter(array_keys($values), ArrayParameterType::INTEGER)),
            )
            ->orderBy('sorting')
            ->addOrderBy('value_id');
        $this->lockRows($qb);
        $existing = [];
        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $existing[(int)$row['attribute']][(int)$row['option_uid']] = $row;
        }

        $changes = [];
        foreach ($values as $attributeUid => $new) {
            $attribute = $this->attributes->get($attributeUid);
            $rows = $existing[$attributeUid] ?? [];
            $old = array_keys($rows);
            if ($old === $new) {
                continue;
            }
            foreach ($rows as $optionUid => $row) {
                if (!in_array($optionUid, $new, true)) {
                    $connection->delete($table, ['value_id' => (int)$row['value_id']], [Connection::PARAM_INT]);
                }
            }
            foreach ($new as $position => $optionUid) {
                $sorting = ($position + 1) * 256;
                if (!isset($rows[$optionUid])) {
                    $connection->insert(
                        $table,
                        ['product' => $product, 'attribute' => $attributeUid, 'option_uid' => $optionUid, 'sorting' => $sorting, 'site' => $site],
                        [...array_fill(0, 4, Connection::PARAM_INT), Connection::PARAM_STR]
                    );
                } elseif ((int)$rows[$optionUid]['sorting'] !== $sorting) {
                    $connection->update($table, ['sorting' => $sorting], ['value_id' => (int)$rows[$optionUid]['value_id']], [Connection::PARAM_INT, Connection::PARAM_INT]);
                }
            }
            $changes[$attributeUid] = $this->change($attribute, $old, $new);
        }
        return $changes;
    }

    /**
     * Storage-form values, language fallback applied; rows of deleted/unknown attributes, of a table that does not
     * match the attribute's current type (frontend_input was changed) and of deleted options are ignored.
     *
     * @param list<int> $products
     * @return array<int, array<int, string|int|list<int>>>
     */
    private function loadStored(array $products, int $language, string $site = ''): array
    {
        $sites = array_values(array_unique(['', $site]));
        $products = array_values(array_unique(array_filter(array_map(intval(...), $products), static fn(int $uid) => $uid > 0)));
        if ($products === []) {
            return [];
        }
        $definitions = $this->attributes->findAll();
        $result = [];
        foreach (array_chunk($products, self::CHUNK_SIZE) as $chunk) {
            foreach (BackendType::cases() as $type) {
                $table = $type->table();
                $qb = $this->queryBuilder($table);
                $qb->from($table)
                    ->where(
                        $qb->expr()->in('product', $qb->createNamedParameter($chunk, ArrayParameterType::INTEGER)),
                        $qb->expr()->in('site', $qb->createNamedParameter($sites, ArrayParameterType::STRING)),
                    );

                if ($type === BackendType::Option) {
                    $rows = $qb->select('product', 'attribute', 'site', 'option_uid')
                        ->orderBy('sorting')->addOrderBy('value_id')
                        ->executeQuery()->fetchAllAssociative();
                    // the store's own selection replaces the general one as a whole
                    $chosen = [];
                    foreach ($rows as $row) {
                        $attribute = $definitions[(int)$row['attribute']] ?? null;
                        if ($attribute?->backendType === $type && $attribute->acceptsSite((string)$row['site'])
                            && in_array((int)$row['option_uid'], $attribute->optionUids, true)) {
                            $chosen[(int)$row['product']][$attribute->uid][(string)$row['site']][] = (int)$row['option_uid'];
                        }
                    }
                    foreach ($chosen as $product => $attributes) {
                        foreach ($attributes as $attributeUid => $bySite) {
                            $result[$product][$attributeUid] = $bySite[$site] ?? $bySite[''] ?? [];
                        }
                    }
                    continue;
                }

                $rows = $qb->select('product', 'attribute', 'language', 'site', 'value')
                    ->andWhere($qb->expr()->in('language', $qb->createNamedParameter(array_unique([0, $language]), ArrayParameterType::INTEGER)))
                    ->executeQuery()->fetchAllAssociative();
                $rank = [];
                foreach ($rows as $row) {
                    $attribute = $definitions[(int)$row['attribute']] ?? null;
                    $rowLanguage = (int)$row['language'];
                    $rowSite = (string)$row['site'];
                    if ($attribute?->backendType !== $type || !$attribute->acceptsLanguage($rowLanguage) || !$attribute->acceptsSite($rowSite)) {
                        continue;
                    }
                    $value = $this->normalizer->fromDatabase($attribute, $row['value']);
                    if ($value === null) {
                        continue;
                    }
                    // (S, L) 4 > ('', L) 3 > (S, 0) 2 > ('', 0) 1; with L = 0 a store value beats the general one
                    $score = ($rowLanguage === $language ? 2 : 0) + ($rowSite !== '' ? 2 : 1);
                    $product = (int)$row['product'];
                    if ($score > ($rank[$product][$attribute->uid] ?? 0)) {
                        $rank[$product][$attribute->uid] = $score;
                        $result[$product][$attribute->uid] = $value;
                    }
                }
            }
        }
        return $result;
    }

    /** @return array{old: mixed, new: mixed} */
    private function change(AttributeDefinition $attribute, string|int|array|null $old, string|int|array|null $new): array
    {
        return ['old' => $this->normalizer->hydrate($attribute, $old), 'new' => $this->normalizer->hydrate($attribute, $new)];
    }

    private function deleteWhere(string $column, int $uid): int
    {
        return $this->connection()->transactional(function (Connection $connection) use ($column, $uid): int {
            $count = 0;
            foreach (BackendType::cases() as $type) {
                $count += $connection->delete($type->table(), [$column => $uid], [Connection::PARAM_INT]);
            }
            return $count;
        });
    }

    /** Serializes concurrent saves of the same product. SQLite has no row locks (and locks the whole file on write). */
    private function lockRows(QueryBuilder $qb): void
    {
        if (!$this->connection()->getDatabasePlatform() instanceof SQLitePlatform) {
            $qb->getConcreteQueryBuilder()->forUpdate();
        }
    }

    private function queryBuilder(string $table): QueryBuilder
    {
        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll();
        return $qb;
    }

    /** All value tables live in the same (default) connection as the product table. */
    private function connection(): Connection
    {
        return $this->connectionPool->getConnectionForTable(BackendType::Varchar->table());
    }
}
