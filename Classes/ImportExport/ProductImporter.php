<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\ImportExport;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use WapplerSystems\Commerce\Attribute\AttributeDefinition;
use WapplerSystems\Commerce\Attribute\AttributeDefinitionRepository;
use WapplerSystems\Commerce\Attribute\BackendType;
use WapplerSystems\Commerce\Product\ProductValueService;
use WapplerSystems\Commerce\ProductType\ProductTypeRegistry;
use WapplerSystems\Commerce\Store\StoreSites;
use WapplerSystems\Commerce\Tax\TaxClass;
use WapplerSystems\Commerce\Value\Exception\ValueValidationFailedException;
use WapplerSystems\Commerce\Value\ValueRepository;

/**
 * Reads a product CSV (format: ProductCsv) into a folder – Magento's "Add/Update" and "Delete" behaviours.
 *
 * Products are found by SKU in the folder. Records go through the DataHandler (permissions, history, slugs, reference
 * index, cache), attribute values through ProductValueService (attribute set, validation, value history, reindex).
 * Order: products → parents, links, tier prices (all SKUs exist by then) → values → store rows → language rows.
 * A faulty row is reported with its line and skipped; the other rows are imported. A dry run checks everything that
 * can be checked without writing.
 */
final class ProductImporter
{
    private const PRODUCT = 'tx_wscommerce_domain_model_product';
    private const LINK = 'tx_wscommerce_domain_model_productlink';
    private const TIER = 'tx_wscommerce_domain_model_tierprice';
    private const SITE_PRICE = 'tx_wscommerce_domain_model_siteprice';

    private ImportResult $result;
    private int $pid = 0;
    /** product created last in this run: the next new one goes after it (CSV order = sorting) */
    private int $lastCreated = 0;
    /** @var array<string, int> sku => uid (folder + created in this run) */
    private array $skus = [];
    /** @var array<string, int> */
    private array $sets = [];
    /** @var array<string, int> */
    private array $groups = [];
    /** @var array<string, int> "Parent/Child" => uid */
    private array $categories = [];
    /** @var array<int, array<string, int>> attribute uid => label => option uid */
    private array $options = [];
    /** @var array<string, AttributeDefinition> code => attribute (columns of this file) */
    private array $columns = [];
    /** @var list<string> */
    private array $stores = [];

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly AttributeDefinitionRepository $attributes,
        private readonly ValueRepository $values,
        private readonly ProductValueService $valueService,
        private readonly ProductTypeRegistry $types,
        private readonly StoreSites $storeSites,
        private readonly ResourceFactory $resourceFactory,
    ) {}

    /**
     * @param 'update'|'delete' $behavior
     */
    public function import(string $file, int $pid, bool $dryRun = false, string $behavior = 'update', int $categoryPid = 0): ImportResult
    {
        $this->result = new ImportResult($dryRun);
        $this->pid = $pid;
        $this->lastCreated = 0;
        $rows = $this->read($file);
        if ($rows === null) {
            return $this->result;
        }
        $this->load($categoryPid > 0 ? $categoryPid : $pid);

        $main = array_filter($rows, static fn(array $r) => ($r['store'] ?? '') === '' && ($r['language'] ?? '') === '');
        if ($behavior === 'delete') {
            $this->delete($main);
            return $this->result;
        }
        $seen = [];
        foreach ($main as $line => $row) {
            if (isset($seen[$row['sku']])) {
                $this->result->error($line, sprintf('SKU "%s" appears twice (first in line %d) – only the first row is imported', $row['sku'], $seen[$row['sku']]));
                unset($main[$line]);
                continue;
            }
            $seen[$row['sku']] = $line;
        }

        $this->fileSkus = array_flip(array_column($main, 'sku'));
        $ok = [];
        foreach ($main as $line => $row) {
            if ($this->product($line, $row)) {
                $ok[$line] = $row;
            }
        }
        foreach ($ok as $line => $row) {
            if (!$this->relations($line, $row)) {
                unset($ok[$line]);
            }
        }
        foreach ($ok as $line => $row) {
            $this->saveValues($line, $row, 0, '');
        }
        foreach ($rows as $line => $row) {
            if (($row['store'] ?? '') !== '' || ($row['language'] ?? '') !== '') {
                $this->scopeRow($line, $row);
            }
        }
        return $this->result;
    }

    /** @return array<int, array<string, string>>|null line => column => cell; null on a broken file */
    private function read(string $file): ?array
    {
        $handle = @fopen($file, 'r');
        if ($handle === false) {
            $this->result->error(0, 'cannot read ' . $file);
            return null;
        }
        $first = (string)fgets($handle);
        $first = preg_replace('/^\xEF\xBB\xBF/', '', $first) ?? $first;
        $delimiter = ProductCsv::detectDelimiter($first);
        $header = array_map(static fn($c) => trim((string)$c), str_getcsv(rtrim($first, "\r\n"), $delimiter, '"', ''));
        if (!in_array('sku', $header, true)) {
            $this->result->error(1, 'the header has no "sku" column');
            fclose($handle);
            return null;
        }
        $this->columns = [];
        foreach ($header as $column) {
            if ($column === '' || in_array($column, ProductCsv::fixedColumns(), true)) {
                continue;
            }
            try {
                $this->columns[$column] = $this->attributes->get($column);
            } catch (\Throwable) {
                $this->result->error(1, sprintf('unknown column "%s" (neither a fixed column nor an attribute code)', $column));
            }
        }
        if (count(array_unique($header)) !== count($header)) {
            $this->result->error(1, 'a column appears twice in the header');
        }
        if ($this->result->hasErrors()) {
            fclose($handle);
            return null;
        }
        $rows = [];
        $line = 1;
        while (($cells = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
            $line++;
            if ($cells === [null] || implode('', array_map('strval', $cells)) === '') {
                continue;
            }
            if (count($cells) > count($header)) {
                $this->result->error($line, sprintf('%d cells, the header has %d columns', count($cells), count($header)));
                continue;
            }
            $row = [];
            foreach ($header as $i => $column) {
                $cell = trim((string)($cells[$i] ?? ''));
                // the export guards formulas with a leading apostrophe
                if (strlen($cell) > 1 && $cell[0] === "'" && in_array($cell[1], ['=', '+', '-', '@'], true)) {
                    $cell = substr($cell, 1);
                }
                $row[$column] = $cell;
            }
            if ($row['sku'] === '') {
                $this->result->error($line, 'empty SKU');
                continue;
            }
            $rows[$line] = $row;
        }
        fclose($handle);
        return $rows;
    }

    /** Lookups: products of the folder, attribute sets, customer groups, categories, stores. */
    private function load(int $categoryPid): void
    {
        $this->skus = [];
        foreach ($this->rows(self::PRODUCT, ['pid' => $this->pid, 'sys_language_uid' => 0]) as $product) {
            $this->skus[(string)$product['sku']] ??= (int)$product['uid'];
        }
        $this->sets = array_map('intval', array_column($this->rows('tx_wscommerce_domain_model_attributeset', []), 'uid', 'title'));
        $this->groups = array_map('intval', array_column($this->rows('fe_groups', []), 'uid', 'title'));
        $this->categories = [];
        $rows = array_column($this->rows('sys_category', ['sys_language_uid' => 0]), null, 'uid');
        foreach ($rows as $uid => $row) {
            $path = [];
            $seen = [];
            for ($current = $row; $current !== null && !isset($seen[$current['uid']]); $current = $rows[(int)$current['parent']] ?? null) {
                $seen[$current['uid']] = true;
                array_unshift($path, str_replace('/', '\/', (string)$current['title']));
            }
            $this->categories[implode('/', $path)] ??= (int)$uid;
        }
        $this->categoryPid = $categoryPid;
        $this->stores = array_map(static fn($site) => $site->getIdentifier(), $this->storeSites->all());
        $this->options = [];
    }

    private int $categoryPid = 0;
    /** @var array<string, int> SKUs of the product rows of this file */
    private array $fileSkus = [];

    /** Create or update the product record (fields, set, categories, images). */
    private function product(int $line, array $row): bool
    {
        $sku = $row['sku'];
        if (mb_strlen($sku) > 64) {
            $this->result->error($line, 'SKU longer than 64 characters');
            return false;
        }
        $uid = $this->skus[$sku] ?? 0;
        $record = [];
        $errors = [];
        foreach (ProductCsv::FIELDS as $field) {
            $cell = $row[$field] ?? '';
            if ($cell === '') {
                continue;
            }
            $value = $cell === ProductCsv::EMPTY ? null : $cell;
            $error = $this->checkField($field, $value);
            if ($error !== null) {
                $errors[] = $error;
                continue;
            }
            $record[$field] = match (true) {
                in_array($field, ['special_from', 'special_to'], true) => $value === null ? 0 : self::timestamp($value),
                default => $value ?? (in_array($field, ['special_price', 'msrp'], true) ? null : ''),
            };
        }
        if (($row['attribute_set'] ?? '') !== '') {
            $record['attribute_set'] = $row['attribute_set'] === ProductCsv::EMPTY ? 0 : ($this->sets[$row['attribute_set']] ?? null);
            if ($record['attribute_set'] === null) {
                $errors[] = sprintf('unknown attribute set "%s"', $row['attribute_set']);
            }
        }
        if (($row['categories'] ?? '') !== '') {
            $uids = [];
            foreach ($row['categories'] === ProductCsv::EMPTY ? [] : ProductCsv::split($row['categories']) as $path) {
                $uids[] = $this->category($path);
            }
            $record['categories'] = implode(',', $uids);
        }
        $images = null;
        if (($row['images'] ?? '') !== '') {
            $images = [];
            foreach ($row['images'] === ProductCsv::EMPTY ? [] : ProductCsv::split($row['images']) as $identifier) {
                try {
                    $file = $this->resourceFactory->retrieveFileOrFolderObject($identifier);
                } catch (\Throwable) {
                    $file = null;
                }
                if (!$file instanceof File) {
                    $errors[] = sprintf('image "%s" not found', $identifier);
                    continue;
                }
                $images[] = $file->getUid();
            }
        }
        if ($uid === 0 && ($row['title'] ?? '') === '') {
            $errors[] = 'a new product needs a title';
        }
        // references are checked before anything is written: a row with a broken reference creates nothing
        $references = ['parent_sku' => ($row['parent_sku'] ?? '') === ProductCsv::EMPTY ? [] : ProductCsv::split($row['parent_sku'] ?? '')];
        foreach (array_keys(ProductCsv::LINKS) as $column) {
            $references[$column] = ($row[$column] ?? '') === ProductCsv::EMPTY ? [] : array_map(static fn(string $e) => trim(explode(':', $e, 2)[0]), ProductCsv::split($row[$column] ?? ''));
        }
        foreach ($references as $column => $skus) {
            foreach ($skus as $reference) {
                if (!isset($this->skus[$reference]) && !isset($this->fileSkus[$reference])) {
                    $errors[] = sprintf('%s: "%s" is no known SKU', $column, $reference);
                }
            }
        }
        if ($errors !== []) {
            array_map(fn(string $e) => $this->result->error($line, $e), $errors);
            return false;
        }
        if ($this->result->dryRun) {
            $uid > 0 ? $this->result->updated++ : $this->result->created++;
            $this->skus[$sku] ??= -$line;
            return true;
        }

        $datamap = [];
        $id = $uid > 0 ? $uid : 'NEWproduct';
        // a new product goes after the one created before it (a positive pid would put each at the top: reversed order)
        $record += $uid > 0 ? [] : ['pid' => $this->lastCreated > 0 ? -$this->lastCreated : $this->pid, 'sku' => $sku, 'product_type' => 'simple', 'hidden' => 0];
        // old file references go after the new ones are written (datamap first, then the delete commands)
        $commands = [];
        if ($images !== null) {
            if ($uid > 0) {
                foreach ($this->rows('sys_file_reference', ['tablenames' => self::PRODUCT, 'fieldname' => 'images', 'uid_foreign' => $uid]) as $reference) {
                    $commands['sys_file_reference'][(int)$reference['uid']]['delete'] = 1;
                }
            }
            $ids = [];
            foreach ($images as $i => $fileUid) {
                $datamap['sys_file_reference']['NEWimg' . $i] = ['uid_local' => $fileUid, 'pid' => $this->pid];
                $ids[] = 'NEWimg' . $i;
            }
            $record['images'] = implode(',', $ids);
        }
        $datamap[self::PRODUCT][$id] = $record;
        $ids = $this->process($datamap, $commands, $line);
        if ($ids === null) {
            return false;
        }
        if ($uid === 0) {
            $this->skus[$sku] = (int)$ids['NEWproduct'];
            $this->lastCreated = $this->skus[$sku];
            $this->result->created++;
        } else {
            $this->result->updated++;
        }
        return true;
    }

    /** Parent, links and tier prices – need every SKU of the file. */
    private function relations(int $line, array $row): bool
    {
        $uid = $this->skus[$row['sku']];
        $record = [];
        $datamap = [];
        $commands = [];
        $errors = [];
        if (($row['parent_sku'] ?? '') !== '') {
            $parent = $row['parent_sku'] === ProductCsv::EMPTY ? 0 : ($this->skus[$row['parent_sku']] ?? null);
            if ($parent === null) {
                $errors[] = sprintf('parent SKU "%s" not found', $row['parent_sku']);
            } elseif ($parent === $uid) {
                $errors[] = 'a product cannot be its own parent';
            } else {
                $record['parent'] = $parent;
            }
        }
        foreach (ProductCsv::LINKS as $column => $type) {
            if (($row[$column] ?? '') === '') {
                continue;
            }
            $ids = [];
            foreach ($row[$column] === ProductCsv::EMPTY ? [] : ProductCsv::split($row[$column]) as $i => $entry) {
                [$sku, $qty] = array_pad(explode(':', $entry, 2), 2, '1');
                $target = $this->skus[trim($sku)] ?? null;
                if ($target === null || !is_numeric($qty)) {
                    $errors[] = sprintf('%s: "%s" %s', $column, $entry, $target === null ? 'is no known SKU' : 'has no numeric quantity');
                    continue;
                }
                $datamap[self::LINK]["NEWlink{$type}x{$i}"] = ['pid' => $this->pid, 'linked_product' => $target, 'default_qty' => $qty];
                $ids[] = "NEWlink{$type}x{$i}";
            }
            $record['links_' . $type] = implode(',', $ids);
            if ($uid > 0) {
                foreach ($this->rows(self::LINK, ['product' => $uid, 'link_type' => $type]) as $old) {
                    $commands[self::LINK][(int)$old['uid']]['delete'] = 1;
                }
            }
        }
        if (($row['tier_prices'] ?? '') !== '') {
            $ids = [];
            foreach ($row['tier_prices'] === ProductCsv::EMPTY ? [] : ProductCsv::split($row['tier_prices']) as $i => $entry) {
                $tier = $this->parseTier($entry);
                if (is_string($tier)) {
                    $errors[] = sprintf('tier price "%s": %s', $entry, $tier);
                    continue;
                }
                $datamap[self::TIER]['NEWtier' . $i] = ['pid' => $this->pid] + $tier;
                $ids[] = 'NEWtier' . $i;
            }
            $record['tier_prices'] = implode(',', $ids);
            if ($uid > 0) {
                foreach ($this->rows(self::TIER, ['product' => $uid]) as $old) {
                    $commands[self::TIER][(int)$old['uid']]['delete'] = 1;
                }
            }
        }
        if ($errors !== []) {
            array_map(fn(string $e) => $this->result->error($line, $e), $errors);
            return false;
        }
        if ($record === [] || $this->result->dryRun) {
            return true;
        }
        $datamap[self::PRODUCT][$uid] = $record;
        return $this->process($datamap, $commands, $line) !== null;
    }

    /** "qty:value[%][@group][#store]" → tier price record or an error message */
    private function parseTier(string $entry): array|string
    {
        if (!preg_match('/^([\d.]+):([\d.]+)(%?)(?:@([^#]+))?(?:#(.+))?$/u', $entry, $m)) {
            return 'expected qty:value[%][@group][#store]';
        }
        $group = trim($m[4] ?? '');
        $store = trim($m[5] ?? '');
        if ($group !== '' && !isset($this->groups[$group])) {
            return sprintf('unknown customer group "%s"', $group);
        }
        if ($store !== '' && !in_array($store, $this->stores, true)) {
            return sprintf('unknown store "%s"', $store);
        }
        return [
            'min_qty' => $m[1],
            'value' => $m[2],
            'value_type' => $m[3] === '%' ? 'discount' : 'fixed',
            'customer_group' => $group !== '' ? $this->groups[$group] : 0,
            'site' => $store,
        ];
    }

    /** Store row (store prices, store values) or language row (title, slug, translated values). */
    private function scopeRow(int $line, array $row): void
    {
        $store = $row['store'] ?? '';
        $language = $row['language'] ?? '';
        if ($store !== '' && $language !== '') {
            $this->result->error($line, 'a row is either a store row or a language row');
            return;
        }
        $uid = $this->skus[$row['sku']] ?? 0;
        if ($uid === 0) {
            $this->result->error($line, sprintf('SKU "%s" not found – store and language rows need the product row first', $row['sku']));
            return;
        }
        $allowed = $store !== '' ? ProductCsv::STORE_FIELDS : ProductCsv::LANGUAGE_FIELDS;
        foreach ([...ProductCsv::FIELDS, ...ProductCsv::RELATIONS] as $column) {
            if (($row[$column] ?? '') !== '' && !in_array($column, $allowed, true)) {
                $this->result->error($line, sprintf('"%s" is the same in all %s – set it in the product row', $column, $store !== '' ? 'stores' : 'languages'));
                return;
            }
        }
        if ($store !== '') {
            if (!in_array($store, $this->stores, true)) {
                $this->result->error($line, sprintf('unknown store "%s"', $store));
                return;
            }
            if ($this->storePrice($line, $uid, $store, $row) && $this->saveValues($line, $row, 0, $store)) {
                $this->result->storeRows++;
            }
            return;
        }
        if (!ctype_digit($language) || (int)$language === 0) {
            $this->result->error($line, sprintf('language "%s": expected the language id (sys_language_uid > 0)', $language));
            return;
        }
        if ($this->translation($line, $uid, (int)$language, $row) && $this->saveValues($line, $row, (int)$language, '')) {
            $this->result->languageRows++;
        }
    }

    private function storePrice(int $line, int $uid, string $store, array $row): bool
    {
        $fields = [];
        foreach (ProductCsv::STORE_FIELDS as $field) {
            if (($row[$field] ?? '') === '') {
                continue;
            }
            $value = $row[$field] === ProductCsv::EMPTY ? null : $row[$field];
            if ($value !== null && !is_numeric($value)) {
                $this->result->error($line, sprintf('%s "%s" is not a number', $field, $value));
                return false;
            }
            $fields[$field] = $value;
        }
        if ($fields === [] || $this->result->dryRun || $uid < 0) {
            return true;
        }
        $existing = $this->rows(self::SITE_PRICE, ['product' => $uid, 'site' => $store])[0] ?? null;
        if ($existing === null && ($fields['price'] ?? null) === null) {
            if (array_key_exists('price', $fields)) {
                return true; // nothing to clear
            }
            $this->result->error($line, 'a new store price needs "price"');
            return false;
        }
        if ($existing !== null && array_key_exists('price', $fields) && $fields['price'] === null) {
            // __EMPTY__ price: the store price is removed, the store uses the general price again
            return $this->process([], [self::SITE_PRICE => [(int)$existing['uid'] => ['delete' => 1]]], $line) !== null;
        }
        if ($existing !== null) {
            return $this->process([self::SITE_PRICE => [(int)$existing['uid'] => $fields]], [], $line) !== null;
        }
        $children = array_map(static fn(array $r) => (int)$r['uid'], $this->rows(self::SITE_PRICE, ['product' => $uid]));
        return $this->process([
            self::SITE_PRICE => ['NEWsiteprice' => ['pid' => $this->pid, 'site' => $store] + $fields],
            self::PRODUCT => [$uid => ['site_prices' => implode(',', [...$children, 'NEWsiteprice'])]],
        ], [], $line) !== null;
    }

    private function translation(int $line, int $uid, int $language, array $row): bool
    {
        $fields = [];
        foreach (ProductCsv::LANGUAGE_FIELDS as $field) {
            $cell = (string)($row[$field] ?? '');
            if ($cell === ProductCsv::EMPTY && !in_array($field, ['title', 'slug'], true)) {
                $fields[$field] = '';
            } elseif ($cell !== '' && $cell !== ProductCsv::EMPTY) {
                $fields[$field] = $cell;
            }
        }
        if ($this->result->dryRun || $uid < 0) {
            return true;
        }
        $translation = (int)($this->rows(self::PRODUCT, ['l10n_parent' => $uid, 'sys_language_uid' => $language])[0]['uid'] ?? 0);
        if ($translation === 0) {
            if ($fields === []) {
                return true; // only translated values
            }
            $dataHandler = $this->dataHandler([], [self::PRODUCT => [$uid => ['localize' => $language]]]);
            $dataHandler->process_cmdmap();
            $translation = (int)($dataHandler->copyMappingArray_merged[self::PRODUCT][$uid] ?? 0);
            if ($dataHandler->errorLog !== [] || $translation === 0) {
                $this->result->error($line, 'translation not created: ' . implode(' | ', $dataHandler->errorLog ?: ['language not available in this folder?']));
                return false;
            }
        }
        return $fields === [] || $this->process([self::PRODUCT => [$translation => $fields]], [], $line) !== null;
    }

    /** Attribute columns of the row through ProductValueService. */
    private function saveValues(int $line, array $row, int $language, string $site): bool
    {
        $values = [];
        foreach ($this->columns as $code => $attribute) {
            $cell = $row[$code] ?? '';
            if ($cell === '') {
                continue;
            }
            if ($language > 0 && !$attribute->acceptsLanguage($language)) {
                $this->result->error($line, sprintf('"%s" is not translatable', $code));
                return false;
            }
            if ($site !== '' && !$attribute->acceptsSite($site)) {
                $this->result->error($line, sprintf('"%s" has no value per store', $code));
                return false;
            }
            if ($cell === ProductCsv::EMPTY) {
                $values[$code] = null;
                continue;
            }
            if ($attribute->backendType === BackendType::Option) {
                $uids = [];
                foreach ($attribute->isMultiple() ? ProductCsv::split($cell) : [$cell] as $label) {
                    $option = $this->option($attribute, $label);
                    if ($option === null) {
                        $this->result->error($line, sprintf('"%s": unknown option "%s"', $code, $label));
                        return false;
                    }
                    $uids[] = $option;
                }
                $values[$code] = $attribute->isMultiple() ? $uids : $uids[0];
                continue;
            }
            $values[$code] = $cell;
        }
        if ($values === []) {
            return true;
        }
        $uid = $this->skus[$row['sku']] ?? 0;
        try {
            if ($this->result->dryRun || $uid <= 0) {
                $normalized = $this->values->normalize($values, $language, $site);
                if ($normalized->errors !== []) {
                    throw new ValueValidationFailedException($normalized->errors);
                }
                return true;
            }
            $this->valueService->save($uid, $values, $language, $site);
            return true;
        } catch (ValueValidationFailedException $e) {
            foreach ($e->errors as $code => $error) {
                $this->result->error($line, sprintf('"%s": %s', $code, $error->getMessage()));
            }
        } catch (\Throwable $e) {
            $this->result->error($line, 'values not saved: ' . $e->getMessage());
        }
        return false;
    }

    /** @param array<int, array<string, string>> $rows */
    private function delete(array $rows): void
    {
        foreach ($rows as $line => $row) {
            $uid = $this->skus[$row['sku']] ?? 0;
            if ($uid === 0) {
                $this->result->error($line, sprintf('SKU "%s" not found', $row['sku']));
                continue;
            }
            if ($this->result->dryRun || $this->process([], [self::PRODUCT => [$uid => ['delete' => 1]]], $line) !== null) {
                $this->result->deleted++;
            }
        }
    }

    /** CSV date of the special price period (server time zone, like the backend form) → timestamp */
    private static function timestamp(string $value): ?int
    {
        foreach (['!Y-m-d H:i:s', '!Y-m-d H:i', '!Y-m-d'] as $format) {
            $date = \DateTimeImmutable::createFromFormat($format, trim($value));
            if ($date !== false && \DateTimeImmutable::getLastErrors() === false) {
                return $date->getTimestamp();
            }
        }
        return null;
    }

    private function checkField(string $field, ?string $value): ?string
    {
        if ($value === null) {
            return in_array($field, ['special_price', 'msrp', 'special_from', 'special_to', 'slug', 'sites', 'short_description', 'description', 'meta_title', 'meta_description'], true) ? null : sprintf('"%s" cannot be emptied', $field);
        }
        return match ($field) {
            'product_type' => $this->types->has($value) ? null : sprintf('unknown product type "%s"', $value),
            'price', 'special_price', 'msrp', 'weight', 'length', 'width', 'height' => is_numeric($value) && (float)$value >= 0 ? null : sprintf('%s "%s" is not a number ≥ 0', $field, $value),
            'special_from', 'special_to' => self::timestamp($value) !== null ? null : sprintf('%s "%s" is not a date (YYYY-MM-DD or YYYY-MM-DD HH:MM)', $field, $value),
            'min_sale_qty', 'max_sale_qty', 'qty_increments' => preg_match('/^\d+$/', $value) ? null : sprintf('%s "%s" is not a whole number ≥ 0', $field, $value),
            'stock' => preg_match('/^-?\d+$/', $value) ? null : sprintf('stock "%s" is not a whole number', $value),
            'backorders', 'manage_stock', 'request_only', 'hidden' => in_array($value, ['0', '1'], true) ? null : sprintf('%s must be 0 or 1', $field),
            'price_type' => in_array($value, ['dynamic', 'fixed'], true) ? null : 'price_type must be dynamic or fixed',
            'visibility' => in_array($value, ['1', '2', '3', '4'], true) ? null : 'visibility must be 1 (not individually), 2 (catalog), 3 (search) or 4 (both)',
            'tax_class' => in_array($value, array_column(TaxClass::tcaItems(), 'value'), true) ? null : sprintf('unknown tax class "%s"', $value),
            'sites' => array_diff(array_map('trim', explode(',', $value)), $this->stores) === [] ? null : sprintf('unknown store in "%s"', $value),
            'title', 'meta_title' => mb_strlen($value) <= 255 ? null : sprintf('%s longer than 255 characters', $field),
            default => null,
        };
    }

    /** Category by path; missing ones are created (Magento does the same), in the dry run only reported. */
    private function category(string $path): int
    {
        $path = trim($path, '/');
        if (isset($this->categories[$path])) {
            return $this->categories[$path];
        }
        $parts = preg_split('#(?<!\\\\)/#', $path) ?: [$path];
        $parentPath = implode('/', array_slice($parts, 0, -1));
        $parent = $parentPath !== '' ? $this->category($parentPath) : 0;
        if ($this->result->dryRun) {
            return $this->categories[$path] = 0;
        }
        $title = str_replace('\/', '/', (string)end($parts));
        $ids = $this->process(['sys_category' => ['NEWcategory' => ['pid' => $this->categoryPid, 'title' => $title, 'parent' => $parent]]], [], 0);
        return $this->categories[$path] = (int)($ids['NEWcategory'] ?? 0);
    }

    private function option(AttributeDefinition $attribute, string $label): ?int
    {
        if (!isset($this->options[$attribute->uid])) {
            $this->options[$attribute->uid] = array_map('intval', array_column($this->rows(AttributeDefinitionRepository::OPTION_TABLE, ['attribute' => $attribute->uid, 'sys_language_uid' => 0]), 'uid', 'label'));
        }
        return $this->options[$attribute->uid][$label] ?? null;
    }

    /** @return array<string, int|string>|null substNEWwithIDs, null on errors (reported) */
    private function process(array $datamap, array $cmdmap, int $line): ?array
    {
        $dataHandler = $this->dataHandler($datamap, $cmdmap);
        if ($datamap !== []) {
            $dataHandler->process_datamap();
        }
        if ($cmdmap !== []) {
            $dataHandler->process_cmdmap();
        }
        if ($dataHandler->errorLog !== []) {
            $this->result->error($line, 'DataHandler: ' . implode(' | ', $dataHandler->errorLog));
            return null;
        }
        return $dataHandler->substNEWwithIDs;
    }

    private function dataHandler(array $datamap, array $cmdmap): DataHandler
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start($datamap, $cmdmap);
        return $dataHandler;
    }

    /** Not deleted rows (hidden ones included). @return list<array<string, mixed>> */
    private function rows(string $table, array $where): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll();
        $qb->select('*')->from($table)->where($qb->expr()->eq('deleted', 0))->orderBy('uid');
        foreach ($where as $field => $value) {
            $qb->andWhere($qb->expr()->eq($field, is_int($value) ? $qb->createNamedParameter($value, Connection::PARAM_INT) : $qb->createNamedParameter($value)));
        }
        return $qb->executeQuery()->fetchAllAssociative();
    }
}
