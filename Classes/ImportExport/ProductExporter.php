<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\ImportExport;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Resource\FileRepository;
use WapplerSystems\Commerce\Attribute\AttributeDefinition;
use WapplerSystems\Commerce\Attribute\AttributeDefinitionRepository;
use WapplerSystems\Commerce\Attribute\BackendType;
use WapplerSystems\Commerce\Value\ValueRepository;

/**
 * Writes the products of a folder as CSV (format: ProductCsv) – the same file the importer reads, so an export can be
 * edited in a spreadsheet and imported again. Bundle options, custom options and download links are not part of the
 * file (edit them in the backend).
 */
final readonly class ProductExporter
{
    private const PRODUCT = 'tx_wscommerce_domain_model_product';

    public function __construct(
        private ConnectionPool $connectionPool,
        private AttributeDefinitionRepository $attributes,
        private ValueRepository $values,
        private FileRepository $files,
    ) {}

    /**
     * @param resource $stream
     * @return int number of products
     */
    public function export(int $pid, $stream, string $delimiter = ';'): int
    {
        $products = $this->products($pid);
        $context = $this->context($products);
        $header = [...ProductCsv::fixedColumns(), ...array_values($context['codes'])];
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, $header, $delimiter, '"', '');
        $write = function (array $row) use ($stream, $header, $delimiter): void {
            fputcsv($stream, array_map(static fn(string $c) => ProductCsv::cell((string)($row[$c] ?? '')), $header), $delimiter, '"', '');
        };
        foreach ($products as $product) {
            $record = $this->record($product, $context);
            $write($record['main']);
            array_map($write, $record['stores']);
            array_map($write, $record['languages']);
        }
        return count($products);
    }

    /**
     * Products in the import format (the CSV columns as keys, values as in the file): the main row, the store rows
     * and the language rows – what the API returns and takes.
     *
     * @param list<array<string, mixed>> $products default-language product rows
     * @return \Generator<int, array{main: array<string, string>, stores: array<string, array<string, string>>, languages: array<int, array<string, string>>}>
     */
    public function records(array $products): \Generator
    {
        $context = $this->context($products);
        foreach ($products as $product) {
            yield (int)$product['uid'] => $this->record($product, $context);
        }
    }

    /** What every row of these products needs: attribute columns, titles, category paths, option labels. */
    private function context(array $products): array
    {
        $bySku = array_column($products, 'sku', 'uid');
        $definitions = array_filter($this->attributes->findAll(), fn(AttributeDefinition $a) => $this->isUsed($a, array_keys($bySku)));
        $codes = array_map(static fn(AttributeDefinition $a) => $a->code, $definitions);
        // attribute codes that collide with fixed columns cannot be exported unambiguously
        $codes = array_diff($codes, ProductCsv::fixedColumns());
        $labels = [];
        foreach ($definitions as $definition) {
            if ($definition->backendType === BackendType::Option) {
                $labels[$definition->uid] = $this->optionLabels($definition->uid);
            }
        }
        return [
            'bySku' => $bySku,
            'definitions' => $definitions,
            'codes' => $codes,
            'labels' => $labels,
            'sets' => $this->titles('tx_wscommerce_domain_model_attributeset'),
            'groups' => $this->titles('fe_groups'),
            'categoryPaths' => $this->categoryPaths(),
        ];
    }

    /** @return array{main: array<string, string>, stores: array<string, array<string, string>>, languages: array<int, array<string, string>>} */
    private function record(array $product, array $context): array
    {
        ['bySku' => $bySku, 'definitions' => $definitions, 'codes' => $codes, 'labels' => $labels, 'sets' => $sets, 'groups' => $groups, 'categoryPaths' => $categoryPaths] = $context;
            $uid = (int)$product['uid'];
            $row = ['sku' => $product['sku']];
            foreach (ProductCsv::FIELDS as $field) {
                $row[$field] = in_array($field, ['special_from', 'special_to'], true)
                    ? ((int)($product[$field] ?? 0) > 0 ? date('Y-m-d H:i', (int)$product[$field]) : '')
                    : self::scalar($product[$field] ?? '');
            }
            $row['attribute_set'] = $sets[(int)$product['attribute_set']] ?? '';
            $row['parent_sku'] = (int)$product['parent'] > 0 ? ($bySku[(int)$product['parent']] ?? $this->skuOf((int)$product['parent'])) : '';
            $row['categories'] = implode(ProductCsv::LIST, array_filter(array_map(static fn(int $c) => $categoryPaths[$c] ?? '', $this->categoriesOf($uid))));
            $row['images'] = implode(ProductCsv::LIST, array_map(
                static fn($reference) => $reference->getOriginalFile()->getCombinedIdentifier(),
                $this->files->findByRelation(self::PRODUCT, 'images', $uid)
            ));
            foreach (ProductCsv::LINKS as $column => $type) {
                $row[$column] = implode(ProductCsv::LIST, array_map(
                    fn(array $link) => ($bySku[(int)$link['linked_product']] ?? $this->skuOf((int)$link['linked_product'])) . ($type === 'grouped' && bccomp((string)$link['default_qty'], '1', 4) !== 0 ? ':' . self::scalar($link['default_qty']) : ''),
                    $this->rows('tx_wscommerce_domain_model_productlink', ['product' => $uid, 'link_type' => $type])
                ));
            }
            $row['tier_prices'] = implode(ProductCsv::LIST, array_map(
                static fn(array $t) => self::scalar($t['min_qty']) . ':' . self::scalar($t['value']) . ($t['value_type'] === 'discount' ? '%' : '')
                    . ((int)$t['customer_group'] > 0 ? '@' . ($groups[(int)$t['customer_group']] ?? '') : '')
                    . ((string)$t['site'] !== '' ? '#' . $t['site'] : ''),
                $this->rows('tx_wscommerce_domain_model_tierprice', ['product' => $uid])
            ));
            foreach ($this->values->findExact($uid) as $attributeUid => $value) {
                if (isset($codes[$attributeUid])) {
                    $row[$codes[$attributeUid]] = $this->format($definitions[$attributeUid], $value, $labels[$attributeUid] ?? []);
                }
            }
            $record = ['main' => $row, 'stores' => [], 'languages' => []];

            // store rows: store prices and store values
            $stores = [];
            foreach ($this->rows('tx_wscommerce_domain_model_siteprice', ['product' => $uid]) as $price) {
                $stores[(string)$price['site']]['price'] = self::scalar($price['price']);
                $stores[(string)$price['site']]['special_price'] = $price['special_price'] === null ? '' : self::scalar($price['special_price']);
            }
            foreach ($this->storesWithValues($uid) as $site) {
                foreach ($this->values->findExact($uid, 0, $site) as $attributeUid => $value) {
                    if (isset($codes[$attributeUid])) {
                        $stores[$site][$codes[$attributeUid]] = $this->format($definitions[$attributeUid], $value, $labels[$attributeUid] ?? []);
                    }
                }
            }
            ksort($stores);
            foreach ($stores as $site => $storeRow) {
                $record['stores'][$site] = ['sku' => $product['sku'], 'store' => $site] + $storeRow;
            }

            // language rows: translated record and translated values
            foreach ($this->translations($uid) as $translation) {
                $language = (int)$translation['sys_language_uid'];
                $languageRow = ['sku' => $product['sku'], 'language' => (string)$language];
                foreach (ProductCsv::LANGUAGE_FIELDS as $field) {
                    $languageRow[$field] = (string)($translation[$field] ?? '');
                }
                foreach ($this->values->findExact($uid, $language) as $attributeUid => $value) {
                    if (isset($codes[$attributeUid])) {
                        $languageRow[$codes[$attributeUid]] = $this->format($definitions[$attributeUid], $value, []);
                    }
                }
                $record['languages'][$language] = $languageRow;
            }
        return $record;
    }

    /** Parents before their variants, otherwise in backend order. @return list<array<string, mixed>> */
    private function products(int $pid): array
    {
        $rows = $this->rows(self::PRODUCT, ['pid' => $pid, 'sys_language_uid' => 0], 'sorting');
        usort($rows, static fn(array $a, array $b) => ((int)$a['parent'] > 0) <=> ((int)$b['parent'] > 0));
        return $rows;
    }

    private function format(AttributeDefinition $attribute, mixed $value, array $labels): string
    {
        if ($attribute->backendType === BackendType::Option) {
            return implode(ProductCsv::LIST, array_map(static fn(int $o) => $labels[$o] ?? (string)$o, is_array($value) ? $value : [(int)$value]));
        }
        return match (true) {
            is_bool($value) => $value ? '1' : '0',
            $value instanceof \DateTimeInterface => $value->format($attribute->isDateOnly() ? 'Y-m-d' : 'Y-m-d H:i:s'),
            default => self::scalar($value),
        };
    }

    /** decimal(12,4) "12.5000" → "12.5", null → "" */
    private static function scalar(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        $value = (string)$value;
        return preg_match('/^-?\d+\.\d+$/', $value) ? rtrim(rtrim($value, '0'), '.') : $value;
    }

    private function isUsed(AttributeDefinition $attribute, array $products): bool
    {
        if ($products === []) {
            return false;
        }
        $qb = $this->connectionPool->getQueryBuilderForTable($attribute->backendType->table());
        return (bool)$qb->count('*')->from($attribute->backendType->table())->where(
            $qb->expr()->eq('attribute', $qb->createNamedParameter($attribute->uid, Connection::PARAM_INT)),
            $qb->expr()->in('product', $qb->createNamedParameter(array_map('intval', $products), Connection::PARAM_INT_ARRAY)),
        )->executeQuery()->fetchOne();
    }

    /** @return list<string> stores with own values of this product */
    private function storesWithValues(int $product): array
    {
        $sites = [];
        foreach (BackendType::cases() as $type) {
            $qb = $this->connectionPool->getQueryBuilderForTable($type->table());
            $sites = [...$sites, ...$qb->select('site')->distinct()->from($type->table())->where(
                $qb->expr()->eq('product', $qb->createNamedParameter($product, Connection::PARAM_INT)),
                $qb->expr()->neq('site', $qb->createNamedParameter('')),
            )->executeQuery()->fetchFirstColumn()];
        }
        return array_values(array_unique($sites));
    }

    /** @return list<array<string, mixed>> */
    private function translations(int $product): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::PRODUCT);
        $qb->getRestrictions()->removeAll();
        return $qb->select('sys_language_uid', 'title', 'slug')->from(self::PRODUCT)->where(
            $qb->expr()->eq('l10n_parent', $qb->createNamedParameter($product, Connection::PARAM_INT)),
            $qb->expr()->gt('sys_language_uid', 0),
            $qb->expr()->eq('deleted', 0),
        )->orderBy('sys_language_uid')->executeQuery()->fetchAllAssociative();
    }

    /** @return list<int> */
    private function categoriesOf(int $product): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable('sys_category_record_mm');
        return array_map('intval', $qb->select('uid_local')->from('sys_category_record_mm')->where(
            $qb->expr()->eq('uid_foreign', $qb->createNamedParameter($product, Connection::PARAM_INT)),
            $qb->expr()->eq('tablenames', $qb->createNamedParameter(self::PRODUCT)),
            $qb->expr()->eq('fieldname', $qb->createNamedParameter('categories')),
        )->orderBy('sorting_foreign')->executeQuery()->fetchFirstColumn());
    }

    /** @return array<int, string> category uid => "Parent/Child" */
    private function categoryPaths(): array
    {
        $rows = array_column($this->rows('sys_category', ['sys_language_uid' => 0]), null, 'uid');
        $paths = [];
        foreach ($rows as $uid => $row) {
            $path = [];
            $seen = [];
            for ($current = $row; $current !== null && !isset($seen[$current['uid']]); $current = $rows[(int)$current['parent']] ?? null) {
                $seen[$current['uid']] = true;
                array_unshift($path, str_replace('/', '\/', (string)$current['title']));
            }
            $paths[(int)$uid] = implode('/', $path);
        }
        return $paths;
    }

    /** @return array<int, string> */
    private function titles(string $table): array
    {
        return array_map('strval', array_column($this->rows($table, []), 'title', 'uid'));
    }

    /** @return array<int, string> option uid => label (default language) */
    private function optionLabels(int $attribute): array
    {
        return array_map('strval', array_column($this->rows(AttributeDefinitionRepository::OPTION_TABLE, ['attribute' => $attribute, 'sys_language_uid' => 0]), 'label', 'uid'));
    }

    private function skuOf(int $product): string
    {
        return (string)($this->rows(self::PRODUCT, ['uid' => $product])[0]['sku'] ?? '');
    }

    /** Not deleted rows (hidden ones included). @return list<array<string, mixed>> */
    private function rows(string $table, array $where, string $orderBy = 'uid'): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll();
        $qb->select('*')->from($table)->where($qb->expr()->eq('deleted', 0))->orderBy($orderBy);
        foreach ($where as $field => $value) {
            $qb->andWhere($qb->expr()->eq($field, is_int($value) ? $qb->createNamedParameter($value, Connection::PARAM_INT) : $qb->createNamedParameter($value)));
        }
        return $qb->executeQuery()->fetchAllAssociative();
    }
}
