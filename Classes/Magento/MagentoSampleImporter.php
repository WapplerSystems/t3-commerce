<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Magento;

use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Crypto\PasswordHashing\PasswordHashFactory;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use WapplerSystems\Commerce\Attribute\AttributeDefinitionRepository;
use WapplerSystems\Commerce\Customer\AddressBook;
use WapplerSystems\Commerce\ImportExport\ProductCsv;
use WapplerSystems\Commerce\ImportExport\ProductImporter;
use WapplerSystems\Commerce\Product\Visibility;
use WapplerSystems\Commerce\Promotion\Condition\ConditionTree;
use WapplerSystems\Commerce\Wishlist\WishlistRepository;

/**
 * The Magento 2 sample data ("Luma", github.com/magento/magento2-sample-data, OSL 3.0 / AFL 3.0) as a shop catalog:
 * attributes with options and colour swatches, attribute sets, categories, about 2000 products of every type with
 * images, links, bundle options and download links, reviews, catalog and cart rules, shipping (flat rate, table
 * rate by order value), the Michigan sales tax, and a customer with addresses and wish list.
 *
 * Products go through the CSV importer (ImportExport\ProductImporter) – the sample files are converted to its format,
 * so validation, slugs, history and the search index work as for any import. Orders are placed separately
 * (MagentoSampleOrders), they need a store with pages.
 *
 * The sample data is not shipped with the extension (licence, size): pass the directory of a checkout.
 */
final class MagentoSampleImporter
{
    private const ATTRIBUTE = 'tx_wscommerce_domain_model_attribute';
    private const OPTION = AttributeDefinitionRepository::OPTION_TABLE;
    private const PRODUCT = 'tx_wscommerce_domain_model_product';
    /** Magento's colour swatches (SwatchesSampleData) */
    private const SWATCHES = ['Black' => '#000000', 'Blue' => '#1857f7', 'Brown' => '#945454', 'Gray' => '#8f8f8f', 'Green' => '#53a828', 'Lavender' => '#ce64d4', 'Multi' => '#ffffff', 'Orange' => '#eb6703', 'Purple' => '#ef3dff', 'Red' => '#ff0000', 'White' => '#ffffff', 'Yellow' => '#ffd500'];
    /** attributes whose values differ between the variants of a configurable product */
    private const VARIANT_AXES = ['color', 'size'];
    public const IMAGE_FOLDER = 'magento-sample';

    private string $dir = '';
    private int $folder = 0;
    /** @var \Closure(string): void */
    private \Closure $log;
    /** @var array<string, array{uid: int, code: string, input: string}> Magento code => attribute of this shop */
    private array $attributes = [];
    /** @var array<int, array<string, string>> attribute uid => lower-case label => label */
    private array $optionLabels = [];
    /** @var array<int, array<string, int>> attribute uid => label => option uid */
    private array $optionUids = [];
    /** @var array<string, int> url_key => category uid */
    private array $categoriesByKey = [];
    /** @var array<string, string> url_key => category path */
    private array $categoryPaths = [];
    /** @var array<string, int> */
    private array $skus = [];
    /** @var array<string, array{uid: int, attributes: list<int>}> set name => its group and attributes */
    private array $groups = [];
    private array $stats = [];

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly ProductImporter $productImporter,
        private readonly AttributeDefinitionRepository $attributeRepository,
        private readonly StorageRepository $storageRepository,
        private readonly AddressBook $addressBook,
        private readonly WishlistRepository $wishlist,
        private readonly PasswordHashFactory $passwordHashFactory,
    ) {}

    /**
     * @param string $dir checkout of magento2-sample-data (contains app/code/Magento and pub/media)
     * @param int $folder storage folder of the store (products, attributes, methods, customers)
     * @param string $site identifier of the store (rules, wish list)
     * @param int $imageStorage public FAL storage for product images; $downloadStorage non-public storage for downloads (0 = no files)
     * @param \Closure(string): void $log
     * @return array<string, int|list<string>> counts and problems
     */
    public function import(string $dir, int $folder, string $site, int $imageStorage, int $downloadStorage, \Closure $log): array
    {
        // absolute: csv() treats a relative name as relative to app/code/Magento, so the glob() results
        // (SimpleProduct, downloadable, bundle, grouped, images) of a relative checkout path were skipped silently
        $this->dir = rtrim((string)realpath($dir), '/');
        if ($this->dir === '' || !is_dir($this->dir . '/app/code/Magento/ConfigurableSampleData/fixtures')) {
            throw new \InvalidArgumentException('Not a magento2-sample-data checkout: ' . $dir, 1797300001);
        }
        $this->folder = $folder;
        $this->log = $log;
        $this->stats = ['problems' => []];

        $this->importAttributes();
        $sets = $this->importAttributeSets();
        $images = $this->copyImages($imageStorage);
        $this->readCategories();
        $this->importProducts($sets, $images);
        $this->loadSkus();
        $this->importBundles();
        $this->importDownloadLinks($downloadStorage);
        $this->importReviews();
        $this->importRules($site);
        $this->importCheckoutConfiguration();
        $this->importCustomer($site);
        return $this->stats;
    }

    // ------------------------------------------------------------------ attributes

    private function importAttributes(): void
    {
        $definitions = [];
        foreach (['CatalogSampleData', 'ConfigurableSampleData', 'DownloadableSampleData'] as $module) {
            foreach ($this->csv("$module/fixtures/attributes.csv") as $row) {
                $code = (string)$row['attribute_code'];
                $options = array_map([self::class, 'text'], self::lines($row['option']));
                // frontend_label: admin label, then the store view label shown to customers (Magento's installer sets
                // both, "Style Bags" / "Style"); attributes here have one label, the customers' one
                $labels = self::lines($row['frontend_label']);
                $definitions[$code] ??= ['label' => self::text((string)end($labels)), 'input' => (string)$row['frontend_input'], 'options' => [], 'sets' => [], 'filterable' => false, 'searchable' => false, 'comparable' => false];
                $definitions[$code]['options'] = array_values(array_unique([...$definitions[$code]['options'], ...$options]));
                $definitions[$code]['sets'] = array_values(array_unique([...$definitions[$code]['sets'], ...self::lines($row['attribute_set'])]));
                $definitions[$code]['filterable'] = $definitions[$code]['filterable'] || (int)$row['is_filterable'] > 0;
                $definitions[$code]['searchable'] = $definitions[$code]['searchable'] || (int)$row['is_searchable'] > 0;
                $definitions[$code]['comparable'] = $definitions[$code]['comparable'] || (int)$row['is_comparable'] > 0;
            }
        }
        $created = 0;
        foreach ($definitions as $code => $definition) {
            $input = match ($definition['input']) {
                'select', 'multiselect', 'boolean', 'textarea', 'date' => $definition['input'],
                'price' => 'decimal',
                default => 'text',
            };
            $existing = $this->connectionPool->getConnectionForTable(self::ATTRIBUTE)
                ->select(['uid', 'code', 'frontend_input'], self::ATTRIBUTE, ['code' => $code, 'deleted' => 0, 'sys_language_uid' => 0])->fetchAssociative();
            if ($existing !== false && $existing['frontend_input'] === $input) {
                $uid = (int)$existing['uid'];
            } else {
                $uid = $this->process([self::ATTRIBUTE => ['NEW1' => [
                    'pid' => $this->folder,
                    'code' => $code,
                    'label' => $definition['label'],
                    'frontend_input' => $input,
                    'is_filterable' => (int)$definition['filterable'],
                    'is_searchable' => (int)$definition['searchable'],
                    'is_comparable' => (int)$definition['comparable'],
                    'is_variant_axis' => (int)in_array($code, self::VARIANT_AXES, true),
                ]]])['NEW1'];
                $created++;
                if ($existing !== false) {
                    $this->stats['problems'][] = sprintf('attribute "%s" exists with another type (%s): imported as "%s"', $code, $existing['frontend_input'], $this->codeOf($uid));
                }
            }
            $this->attributes[$code] = ['uid' => $uid, 'code' => $this->codeOf($uid), 'input' => $input, 'sets' => $definition['sets']];
            if (in_array($input, ['select', 'multiselect'], true)) {
                $this->addOptions($uid, $definition['options'], $code === 'color');
            }
        }
        $this->attributeRepository->reset();
        $this->stats['attributes'] = count($definitions);
        ($this->log)(sprintf('attributes: %d (%d created)', count($definitions), $created));
    }

    /** Adds the missing options (labels compared case-insensitively) and remembers label → uid. */
    private function addOptions(int $attribute, array $labels, bool $swatches): void
    {
        $this->loadOptions($attribute);
        $datamap = [];
        foreach ($labels as $i => $label) {
            if ($label === '' || isset($this->optionLabels[$attribute][mb_strtolower($label)])) {
                continue;
            }
            $datamap[self::OPTION]['NEW' . $i] = ['pid' => $this->folder, 'attribute' => $attribute, 'label' => $label] + ($swatches && isset(self::SWATCHES[$label]) ? ['swatch' => self::SWATCHES[$label]] : []);
            $this->optionLabels[$attribute][mb_strtolower($label)] = $label;
        }
        if ($datamap !== []) {
            // as inline children of the attribute (foreign field + sorting through the DataHandler)
            $existing = array_values($this->optionUids[$attribute] ?? []);
            $datamap[self::ATTRIBUTE][$attribute] = ['options' => implode(',', [...$existing, ...array_keys($datamap[self::OPTION])])];
            $this->process($datamap);
            $this->loadOptions($attribute);
        }
    }

    private function loadOptions(int $attribute): void
    {
        $rows = $this->connectionPool->getConnectionForTable(self::OPTION)
            ->select(['uid', 'label'], self::OPTION, ['attribute' => $attribute, 'deleted' => 0, 'sys_language_uid' => 0], [], ['sorting' => 'ASC'])->fetchAllAssociative();
        $this->optionUids[$attribute] = array_map('intval', array_column($rows, 'uid', 'label'));
        foreach ($rows as $row) {
            $this->optionLabels[$attribute][mb_strtolower((string)$row['label'])] = (string)$row['label'];
        }
    }

    /** @return array<string, int> set name => uid */
    private function importAttributeSets(): array
    {
        $members = [];
        foreach ($this->attributes as $attribute) {
            foreach ($attribute['sets'] as $set) {
                $members[$set][] = $attribute['uid'];
            }
        }
        $datamap = [];
        $i = 0;
        foreach ($members as $set => $uids) {
            $i++;
            $datamap['tx_wscommerce_domain_model_attributeset']['NEWset' . $i] = ['pid' => $this->folder, 'title' => $set, 'groups' => 'NEWgroup' . $i];
            $datamap['tx_wscommerce_domain_model_attributegroup']['NEWgroup' . $i] = ['pid' => $this->folder, 'title' => 'Product details', 'attributes' => implode(',', array_unique($uids))];
        }
        $ids = $this->process($datamap);
        $sets = [];
        $i = 0;
        foreach ($members as $set => $uids) {
            $sets[$set] = (int)$ids['NEWset' . ++$i];
            $this->groups[$set] = ['uid' => (int)$ids['NEWgroup' . $i], 'attributes' => array_values(array_unique($uids))];
        }
        $this->stats['attribute_sets'] = count($sets);
        ($this->log)(sprintf('attribute sets: %d', count($sets)));
        return $sets;
    }

    // ------------------------------------------------------------------ images and categories

    /** @return array<string, string> Magento image path ("/m/h/mh01-gray_main.jpg") => FAL identifier */
    private function copyImages(int $storageUid): array
    {
        $source = $this->dir . '/pub/media/catalog/product';
        $storage = $this->storageRepository->findByUid($storageUid) ?? throw new \InvalidArgumentException('Storage ' . $storageUid . ' not found', 1797300002);
        $base = (string)($storage->getConfiguration()['basePath'] ?? 'fileadmin/');
        $base = str_starts_with($base, '/') ? $base : Environment::getPublicPath() . '/' . $base;
        $target = rtrim($base, '/') . '/' . self::IMAGE_FOLDER . '/catalog/product';
        $map = [];
        $copied = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file->isFile() || !preg_match('/\.(jpe?g|png|gif|webp)$/i', $file->getFilename())) {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($source));
            $destination = $target . $relative;
            if (!is_file($destination)) {
                GeneralUtility::mkdir_deep(dirname($destination));
                copy($file->getPathname(), $destination);
                $copied++;
            }
            $map[$relative] = $storageUid . ':/' . self::IMAGE_FOLDER . '/catalog/product' . $relative;
        }
        $this->stats['images'] = count($map);
        ($this->log)(sprintf('images: %d (%d copied to storage %d)', count($map), $copied, $storageUid));
        return $map;
    }

    /** url_key → category path, from the category files of the sample modules (for rules: "url_key=pants-men"). */
    private function readCategories(): void
    {
        foreach (['CatalogSampleData', 'ConfigurableSampleData', 'DownloadableSampleData'] as $module) {
            foreach ($this->csv("$module/fixtures/categories.csv") as $row) {
                $path = trim(trim((string)$row['path'], '/') . '/' . self::text((string)$row['name']), '/');
                $this->categoryPaths[(string)$row['url_key']] = $path;
            }
        }
    }

    // ------------------------------------------------------------------ products

    /**
     * @param array<string, int> $sets
     * @param array<string, string> $images
     */
    private function importProducts(array $sets, array $images): void
    {
        $msrp = array_column($this->csv('MsrpSampleData/fixtures/products_msrp.csv'), 'msrp', 'sku');
        $links = $this->readLinks();
        $rows = [];

        // configurable products and their variants (Magento's product export format)
        $parents = [];
        $export = $this->csv('ConfigurableSampleData/fixtures/products.csv');
        foreach ($export as $row) {
            foreach (explode('|', (string)$row['configurable_variations']) as $variation) {
                if (preg_match('/sku=([^,]+)/', $variation, $m)) {
                    $parents[$m[1]] = (string)$row['sku'];
                }
            }
        }
        foreach ($export as $row) {
            $rows[] = $this->exportRow($row, $images, $parents[$row['sku']] ?? '');
        }
        // simple, downloadable, bundle and grouped products (the sample modules' own format)
        $files = [
            ...glob($this->dir . '/app/code/Magento/CatalogSampleData/fixtures/SimpleProduct/products_*.csv'),
            $this->dir . '/app/code/Magento/DownloadableSampleData/fixtures/products_training_video_download.csv',
            $this->dir . '/app/code/Magento/BundleSampleData/fixtures/yoga_bundle.csv',
            $this->dir . '/app/code/Magento/GroupedProductSampleData/fixtures/yoga_grouped.csv',
        ];
        $sampleImages = [];
        foreach ([...glob($this->dir . '/app/code/Magento/*/fixtures/**/images_*.csv') ?: [], ...glob($this->dir . '/app/code/Magento/*/fixtures/images_*.csv') ?: []] as $file) {
            foreach ($this->csv($file) as $image) {
                foreach (self::lines($image['image']) as $path) {
                    $sampleImages[$image['sku']][] = $path;
                }
            }
        }
        foreach ($files as $file) {
            $type = match (true) {
                str_contains($file, 'download') => 'downloadable',
                str_contains($file, 'bundle') => 'bundle',
                str_contains($file, 'grouped') => 'grouped',
                default => 'simple',
            };
            foreach ($this->csv($file) as $row) {
                $rows[] = $this->sampleRow($row, $type, $images, $sampleImages[$row['sku']] ?? []);
            }
        }
        // links to SKUs that are not in the data (the sample has a few) are dropped – the CSV import would refuse the row
        $known = array_flip(array_column($rows, 'sku'));
        $attributeCodes = array_column($this->attributes, 'uid', 'code');
        $needed = [];
        foreach ($rows as $i => $row) {
            $rows[$i]['msrp'] = isset($msrp[$row['sku']]) ? (string)$msrp[$row['sku']] : '';
            foreach (['related', 'upsell', 'crosssell'] as $type) {
                $targets = $links[$type][$row['sku']] ?? [];
                foreach (array_diff($targets, array_keys($known)) as $unknown) {
                    $this->stats['problems'][] = sprintf('%s: %s link to unknown SKU %s dropped', $row['sku'], $type, $unknown);
                }
                $rows[$i][$type . '_skus'] = implode(ProductCsv::LIST, array_values(array_intersect($targets, array_keys($known))));
            }
            // attributes a product has a value for belong to its set (Magento's installer adds them as well)
            foreach ($row as $column => $value) {
                if ($value !== '' && isset($attributeCodes[$column]) && isset($this->groups[$row['attribute_set']])) {
                    $needed[$row['attribute_set']][$attributeCodes[$column]] = true;
                }
            }
            if (!isset($sets[$row['attribute_set']]) && $row['attribute_set'] !== '') {
                $this->stats['problems'][] = sprintf('%s: attribute set "%s" unknown', $row['sku'], $row['attribute_set']);
                $rows[$i]['attribute_set'] = '';
            }
        }

        $groups = [];
        foreach ($needed as $set => $uids) {
            $missing = array_diff(array_keys($uids), $this->groups[$set]['attributes']);
            if ($missing !== []) {
                $this->groups[$set]['attributes'] = [...$this->groups[$set]['attributes'], ...$missing];
                $groups[$this->groups[$set]['uid']] = ['attributes' => implode(',', $this->groups[$set]['attributes'])];
            }
        }
        if ($groups !== []) {
            $this->process(['tx_wscommerce_domain_model_attributegroup' => $groups]);
        }
        $file = GeneralUtility::tempnam('wsc_magento_', '.csv');
        $this->writeCsv($file, $rows);
        ($this->log)(sprintf('products: importing %d rows …', count($rows)));
        $result = $this->productImporter->import($file, $this->folder);
        @unlink($file);
        foreach ($result->messages() as $message) {
            $this->stats['problems'][] = $message;
        }
        $this->stats['products'] = $result->created + $result->updated;
        ($this->log)(sprintf('products: %d created, %d updated, %d problems', $result->created, $result->updated, count($result->errors)));
    }

    /** A row of Magento's product export (catalog_product export / import format) → the shop's CSV row. */
    private function exportRow(array $row, array $images, string $parent): array
    {
        $values = [];
        // "material=Wool,pattern=Color-Blocked,climate=All-weather|Cool" – multiselect values are "|" separated
        foreach (preg_split('/,(?=[a-z0-9_]+=)/', (string)$row['additional_attributes']) ?: [] as $pair) {
            [$code, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if ($code !== '' && !in_array($code, ['has_options', 'required_options'], true)) {
                $values[$code] = explode('|', $value);
            }
        }
        $categories = [];
        foreach (explode(',', (string)$row['categories']) as $path) {
            $path = trim((string)preg_replace('#^Default Category/?#', '', trim($path)), '/');
            if ($path !== '') {
                $categories = [...$categories, ...self::withAncestors($path)];
            }
        }
        $pictures = array_values(array_unique(array_filter([(string)$row['base_image'], ...explode(',', (string)$row['additional_images'])])));
        return $this->row([
            'sku' => (string)$row['sku'],
            'product_type' => (string)$row['product_type'],
            'title' => self::text((string)$row['name']),
            'slug' => (string)$row['url_key'],
            'price' => (string)$row['price'],
            'special_price' => (string)$row['special_price'],
            'weight' => (string)$row['weight'],
            'stock' => (string)(int)$row['qty'],
            'hidden' => (string)$row['product_online'] === '2' ? '1' : '0',
            'visibility' => (string)Visibility::fromMagento((string)$row['visibility']),
            'description' => (string)$row['description'],
            'short_description' => (string)$row['short_description'],
            'meta_title' => (string)$row['meta_title'],
            'meta_description' => (string)$row['meta_description'],
            'attribute_set' => (string)$row['attribute_set_code'],
            'parent_sku' => $parent,
            'categories' => $categories,
        ], $values, $pictures, $images);
    }

    /** A row of the sample modules' own files (category lines are levels, values one per line). */
    private function sampleRow(array $row, string $type, array $images, array $pictures): array
    {
        $values = [];
        foreach ($row as $column => $value) {
            if (isset($this->attributes[$column]) && trim((string)$value) !== '') {
                $values[$column] = self::lines($value);
            }
        }
        $levels = self::lines($row['category'] ?? '');
        $path = implode('/', $levels);
        return $this->row([
            'sku' => (string)$row['sku'],
            'product_type' => $type,
            'title' => self::text((string)$row['name']),
            'slug' => '',
            'price' => $type === 'bundle' || $type === 'grouped' ? '' : (string)($row['price'] ?? ''),
            'special_price' => (string)($row['special_price'] ?? ''),
            'stock' => isset($row['qty']) && $type !== 'downloadable' ? (string)(int)$row['qty'] : '',
            'hidden' => '0',
            // the parts of the bundle and the grouped product are "not visible individually"
            'visibility' => (string)Visibility::fromMagento((string)($row['visibility'] ?? '')),
            'description' => (string)($row['description'] ?? ''),
            'short_description' => (string)($row['short_description'] ?? ''),
            'meta_description' => (string)($row['meta_description'] ?? ''),
            'attribute_set' => (string)($row['attribute_set'] ?? ''),
            'categories' => $path !== '' ? self::withAncestors($path) : [],
            'grouped_skus' => $type === 'grouped' ? implode(ProductCsv::LIST, array_map('trim', explode(',', (string)$row['associated_sku']))) : '',
            'price_type' => $type === 'bundle' ? 'dynamic' : '',
        ], $values, $pictures, $images);
    }

    /** Common part: attribute values to option labels of this shop, images to FAL identifiers. */
    private function row(array $fields, array $values, array $pictures, array $images): array
    {
        $fields['categories'] = implode(ProductCsv::LIST, array_values(array_unique($fields['categories'])));
        $fields['images'] = implode(ProductCsv::LIST, array_values(array_unique(array_filter(array_map(static fn(string $p) => $images[$p] ?? null, $pictures)))));
        $fields['tax_class'] = 'standard';
        foreach ($values as $code => $list) {
            $attribute = $this->attributes[$code] ?? null;
            if ($attribute === null) {
                continue;
            }
            $list = array_values(array_filter(array_map(static fn($v) => self::text((string)$v), $list), static fn(string $v) => $v !== ''));
            $cell = match ($attribute['input']) {
                'boolean' => in_array(mb_strtolower($list[0] ?? ''), ['1', 'yes'], true) ? '1' : '0',
                'select', 'multiselect' => implode(ProductCsv::LIST, $this->labels($attribute['uid'], $attribute['input'] === 'select' ? array_slice($list, 0, 1) : $list)),
                default => implode(', ', $list),
            };
            $fields[$attribute['code']] = $cell;
        }
        return $fields;
    }

    /** Option labels as stored (case-insensitive match); unknown labels are added to the attribute. */
    private function labels(int $attribute, array $labels): array
    {
        $missing = array_filter($labels, fn(string $l) => !isset($this->optionLabels[$attribute][mb_strtolower($l)]));
        if ($missing !== []) {
            $this->addOptions($attribute, array_values($missing), false);
        }
        return array_map(fn(string $l) => $this->optionLabels[$attribute][mb_strtolower($l)], $labels);
    }

    /** @return array{related: array<string, list<string>>, upsell: array<string, list<string>>, crosssell: array<string, list<string>>} */
    private function readLinks(): array
    {
        $links = ['related' => [], 'upsell' => [], 'crosssell' => []];
        $files = [
            ...glob($this->dir . '/app/code/Magento/*/fixtures/Link{s,}/*.csv', GLOB_BRACE) ?: [],
            ...glob($this->dir . '/app/code/Magento/ProductLinksSampleData/fixtures/*.csv') ?: [],
        ];
        foreach ($files as $file) {
            $type = basename($file, '.csv');
            if (!isset($links[$type])) {
                continue;
            }
            foreach ($this->csv($file) as $row) {
                $links[$type][$row['sku']] = array_values(array_unique([...$links[$type][$row['sku']] ?? [], ...self::lines($row['linked_sku'])]));
            }
        }
        return $links;
    }

    private function loadSkus(): void
    {
        $rows = $this->connectionPool->getConnectionForTable(self::PRODUCT)
            ->select(['uid', 'sku'], self::PRODUCT, ['pid' => $this->folder, 'deleted' => 0, 'sys_language_uid' => 0])->fetchAllAssociative();
        $this->skus = array_map('intval', array_column($rows, 'uid', 'sku'));
    }

    // ------------------------------------------------------------------ bundles, downloads

    /** "Sprite Stasis Ball|radio:24-WG081-blue,24-WG082-blue" – one option per line, the first selection is the default. */
    private function importBundles(): void
    {
        $datamap = [];
        $count = 0;
        foreach ($this->csv('BundleSampleData/fixtures/yoga_bundle.csv') as $row) {
            $bundle = $this->skus[$row['sku']] ?? 0;
            $options = [];
            foreach (self::lines($row['bundle_options']) as $o => $line) {
                [$title, $rest] = array_pad(explode('|', $line, 2), 2, '');
                [$input, $skus] = array_pad(explode(':', $rest, 2), 2, '');
                $selections = [];
                foreach (array_map('trim', explode(',', $skus)) as $s => $sku) {
                    if (!isset($this->skus[$sku])) {
                        $this->stats['problems'][] = sprintf('bundle %s: part %s not found', $row['sku'], $sku);
                        continue;
                    }
                    $id = 'NEWsel' . $o . 'x' . $s;
                    $datamap['tx_wscommerce_domain_model_bundleselection'][$id] = ['pid' => $this->folder, 'selection_product' => $this->skus[$sku], 'default_qty' => 1, 'is_default' => (int)($s === 0)];
                    $selections[] = $id;
                }
                $id = 'NEWopt' . $o;
                $datamap['tx_wscommerce_domain_model_bundleoption'][$id] = ['pid' => $this->folder, 'title' => $title, 'input_type' => in_array($input, ['select', 'radio', 'checkbox', 'multi'], true) ? $input : 'radio', 'is_required' => 1, 'selections' => implode(',', $selections)];
                $options[] = $id;
            }
            if ($bundle > 0 && $options !== []) {
                $datamap[self::PRODUCT][$bundle] = ['bundle_options' => implode(',', $options)];
                $count++;
            }
        }
        if ($datamap !== []) {
            $this->process($datamap);
        }
        ($this->log)(sprintf('bundles: %d', $count));
    }

    /** Download links of the training videos; the file (a short MP4) goes into the non-public download storage. */
    private function importDownloadLinks(int $storageUid): void
    {
        $storage = $storageUid > 0 ? $this->storageRepository->findByUid($storageUid) : null;
        $folder = null;
        if ($storage !== null) {
            $folder = $storage->hasFolder(self::IMAGE_FOLDER) ? $storage->getFolder(self::IMAGE_FOLDER) : $storage->createFolder(self::IMAGE_FOLDER);
        }
        $datamap = [];
        $files = [];
        foreach ($this->csv('DownloadableSampleData/fixtures/downloadable_data_training_video_download.csv') as $i => $row) {
            $product = $this->skus[$row['product_sku']] ?? 0;
            if ($product === 0) {
                continue;
            }
            $link = ['pid' => $this->folder, 'product' => $product, 'title' => self::text((string)$row['link_item_title']), 'price' => 0];
            $source = $this->dir . '/pub/media/downloadable/files/links' . $row['link_item_file'];
            if ($folder !== null && is_file($source)) {
                $name = basename($source);
                $files[$name] ??= $folder->hasFile($name) ? $storage->getFileInFolder($name, $folder) : $storage->addFile($source, $folder, $name, \TYPO3\CMS\Core\Resource\Enum\DuplicationBehavior::REPLACE, false);
                $datamap['sys_file_reference']['NEWfile' . $i] = ['uid_local' => $files[$name]->getUid(), 'pid' => $this->folder];
                $link['file'] = 'NEWfile' . $i;
            }
            $datamap['tx_wscommerce_domain_model_downloadablelink']['NEWlink' . $i] = $link;
        }
        if ($datamap !== []) {
            $this->process($datamap);
        }
        ($this->log)(sprintf('download links: %d%s', count($datamap['tx_wscommerce_domain_model_downloadablelink'] ?? []), $folder === null ? ' (without files: no download storage)' : ''));
    }

    // ------------------------------------------------------------------ reviews, rules

    private function importReviews(): void
    {
        $datamap = [];
        $skipped = [];
        foreach ($this->csv('ReviewSampleData/fixtures/products_reviews.csv') as $i => $row) {
            $product = $this->skus[$row['sku']] ?? 0;
            if ($product === 0) {
                $skipped[$row['sku']] = true;
                continue;
            }
            $datamap['tx_wscommerce_domain_model_review']['NEW' . $i] = [
                'pid' => $this->folder,
                'product' => $product,
                'rating' => max(1, min(5, (int)$row['rating_value'])),
                'title' => mb_substr(self::text((string)$row['title']), 0, 255),
                'text' => self::text((string)$row['review']),
                'author' => mb_substr(self::text((string)$row['reviewer']), 0, 255),
                'hidden' => 0,
            ];
        }
        // in portions: the review hook recalculates the product's average for every record
        foreach (array_chunk($datamap['tx_wscommerce_domain_model_review'] ?? [], 100, true) as $chunk) {
            $this->process(['tx_wscommerce_domain_model_review' => $chunk]);
        }
        $this->stats['reviews'] = count($datamap['tx_wscommerce_domain_model_review'] ?? []);
        if ($skipped !== []) {
            $this->stats['problems'][] = sprintf('reviews of %d SKUs not in the data skipped (%s …)', count($skipped), implode(', ', array_slice(array_keys($skipped), 0, 5)));
        }
        ($this->log)(sprintf('reviews: %d', $this->stats['reviews']));
    }

    private function importRules(string $site): void
    {
        $converter = new MagentoRuleConverter(
            $this->categoryIds(...),
            fn(string $code) => $this->attributes[$code]['uid'] ?? null,
            fn(int $attribute, string $value) => (string)($this->optionUids[$attribute][$this->optionLabels[$attribute][mb_strtolower($value)] ?? $value] ?? $value),
        );
        $datamap = [];
        foreach ($this->csv('CatalogRuleSampleData/fixtures/catalog_rules.csv') as $i => $row) {
            $selection = $converter->catalogSelection((string)$row['conditions_serialized']);
            [$action, $discount] = MagentoRuleConverter::action((string)$row['simple_action'], (string)$row['discount_amount'], true);
            $datamap['tx_wscommerce_domain_model_pricerule']['NEWcat' . $i] = [
                'pid' => $this->folder, 'title' => self::text((string)$row['name']), 'rule_type' => 'catalog', 'hidden' => (int)!(bool)$row['is_active'],
                'sites' => $site, 'action_type' => $action, 'discount' => $discount,
                'categories' => implode(',', array_unique($selection['categories'])), 'skus' => implode("\n", $selection['skus']),
            ];
        }
        foreach ($this->csv('SalesRuleSampleData/fixtures/sales_rules.csv') as $i => $row) {
            [$action, $discount] = MagentoRuleConverter::action((string)$row['simple_action'], (string)$row['discount_amount'], false);
            $datamap['tx_wscommerce_domain_model_pricerule']['NEWcart' . $i] = [
                'pid' => $this->folder, 'title' => self::text((string)$row['name']), 'rule_type' => 'cart', 'hidden' => (int)!(bool)$row['is_active'],
                'sites' => $site, 'action_type' => $action, 'discount' => $discount,
                'discount_step' => (int)$row['discount_step'], 'stop_further' => (int)$row['stop_rules_processing'],
                'apply_to_shipping' => (int)$row['apply_to_shipping'], 'free_shipping' => MagentoRuleConverter::freeShipping((string)$row['simple_free_shipping']),
                'coupon_code' => (string)$row['coupon_type'] === '2' ? strtoupper((string)$row['coupon_code']) : '',
                'uses_per_customer' => (int)$row['uses_per_customer'],
                'conditions' => ConditionTree::toJson($converter->cartConditions((string)$row['conditions_serialized'])),
                'actions' => ConditionTree::toJson($converter->cartActions((string)$row['actions_serialized'])),
            ];
        }
        $this->process($datamap);
        foreach ($converter->skipped() as $skipped) {
            $this->stats['problems'][] = 'rule: not translated: ' . $skipped;
        }
        $this->stats['rules'] = count($datamap['tx_wscommerce_domain_model_pricerule'] ?? []);
        ($this->log)(sprintf('price rules: %d', $this->stats['rules']));
    }

    /** "url_key=pants-women,url_key=pants-men" or Magento ids → category uids of this shop (created by the import). */
    private function categoryIds(string $value): array
    {
        $uids = [];
        foreach (array_map('trim', explode(',', $value)) as $part) {
            $key = str_starts_with($part, 'url_key=') ? substr($part, 8) : $part;
            $path = $this->categoryPaths[$key] ?? null;
            $uid = $path !== null ? $this->categoryByPath($path) : 0;
            if ($uid > 0) {
                $uids[] = $uid;
            } else {
                $this->stats['problems'][] = 'rule: category ' . $part . ' not found';
            }
        }
        return $uids;
    }

    private function categoryByPath(string $path): int
    {
        $parent = 0;
        foreach (explode('/', $path) as $title) {
            $uid = (int)$this->connectionPool->getConnectionForTable('sys_category')
                ->select(['uid'], 'sys_category', ['pid' => $this->folder, 'parent' => $parent, 'title' => $title, 'deleted' => 0, 'sys_language_uid' => 0])->fetchOne();
            if ($uid === 0) {
                return 0;
            }
            $parent = $uid;
        }
        return $parent;
    }

    // ------------------------------------------------------------------ checkout configuration, customer

    /** Michigan sales tax, flat rate and table rate (by order value), check / money order – as in the sample store. */
    private function importCheckoutConfiguration(): void
    {
        $datamap = [];
        foreach ($this->csv('TaxSampleData/fixtures/tax_rate.csv') as $i => $row) {
            $datamap['tx_wscommerce_domain_model_taxrate']['NEWtax' . $i] = ['pid' => $this->folder, 'title' => (string)$row['code'], 'tax_class' => 'standard', 'country' => (string)$row['tax_country_id'], 'region' => (string)$row['tax_region_name'], 'rate' => (string)$row['rate']];
        }
        // table rate: one method per group of regions with the same steps ("*" = the rest of the country)
        $byRegion = [];
        $countries = [];
        foreach ($this->csv('OfflineShippingSampleData/fixtures/tablerate.csv') as $row) {
            $byRegion[(string)$row['region']][] = $row['order_subtotal'] . ' = ' . $row['price'];
            $countries[] = $row['country'];
        }
        $countries = implode(',', array_unique($countries)) ?: 'US';
        $groups = [];
        foreach ($byRegion as $region => $steps) {
            $groups[implode("\n", $steps)][] = $region;
        }
        $special = array_values(array_filter(array_keys($byRegion), static fn(string $r) => $r !== '*'));
        $i = 0;
        foreach ($groups as $steps => $regions) {
            $rest = in_array('*', $regions, true);
            $datamap['tx_wscommerce_domain_model_shippingmethod']['NEWrate' . ++$i] = [
                'pid' => $this->folder,
                'title' => 'Best Way' . ($rest ? '' : ' (' . implode(', ', $regions) . ')'),
                'description' => 'Table rate by order value',
                'price' => explode(' = ', explode("\n", $steps)[0])[1] ?? '0',
                'value_rates' => $steps,
                'countries' => $countries,
                'regions' => $rest ? implode(', ', array_map(static fn(string $r) => '!' . $r, $special)) : implode(', ', $regions),
                'tax_class' => 'standard',
            ];
        }
        $datamap['tx_wscommerce_domain_model_shippingmethod']['NEWship1'] = ['pid' => $this->folder, 'title' => 'Flat Rate', 'description' => 'Fixed', 'price' => '5', 'countries' => $countries, 'tax_class' => 'standard'];
        $datamap['tx_wscommerce_domain_model_paymentmethod']['NEWpay1'] = ['pid' => $this->folder, 'title' => 'Check / Money order', 'provider' => 'prepayment', 'description' => 'Send your check or money order; we ship when it has arrived.'];
        $this->process($datamap);
        ($this->log)('checkout: tax rate, 2 shipping methods, 1 payment method');
    }

    /** The sample customer (Veronica Costello) with address and wish list; her orders: MagentoSampleOrders. */
    private function importCustomer(string $site): void
    {
        $group = $this->process(['fe_groups' => ['NEW1' => ['pid' => $this->folder, 'title' => 'General']]])['NEW1'];
        foreach ($this->csv('CustomerSampleData/fixtures/customer_profile.csv') as $row) {
            $street = json_decode((string)$row['street'], true);
            $street = trim(implode(' ', is_array($street) ? $street : [(string)$row['street']]));
            $connection = $this->connectionPool->getConnectionForTable('fe_users');
            $uid = (int)$connection->select(['uid'], 'fe_users', ['username' => $row['email'], 'pid' => $this->folder, 'deleted' => 0])->fetchOne();
            if ($uid === 0) {
                $connection->insert('fe_users', [
                    'pid' => $this->folder, 'tstamp' => time(), 'crdate' => time(), 'usergroup' => (string)$group,
                    'username' => (string)$row['email'], 'email' => (string)$row['email'],
                    'password' => $this->passwordHashFactory->getDefaultHashInstance('FE')->getHashedPassword((string)$row['password']),
                    'first_name' => (string)$row['firstname'], 'last_name' => (string)$row['lastname'], 'name' => $row['firstname'] . ' ' . $row['lastname'],
                    'address' => $street, 'zip' => (string)$row['postcode'], 'city' => (string)$row['city'], 'country' => (string)$row['country_id'], 'telephone' => (string)$row['telephone'],
                ]);
                $uid = (int)$connection->lastInsertId();
            }
            $this->addressBook->save($uid, 0, ['first_name' => (string)$row['firstname'], 'last_name' => (string)$row['lastname'], 'street' => $street, 'zip' => (string)$row['postcode'], 'city' => (string)$row['city'], 'region' => (string)$row['region'], 'country' => (string)$row['country_id']], true, true);
            foreach ($this->csv('WishlistSampleData/fixtures/wishlist.csv') as $wish) {
                if ($wish['customer_email'] !== $row['email']) {
                    continue;
                }
                foreach (self::lines($wish['product_list']) as $sku) {
                    if (isset($this->skus[$sku])) {
                        $this->wishlist->add($uid, $site, $this->skus[$sku], time());
                    }
                }
            }
            $this->stats['customers'] = ($this->stats['customers'] ?? 0) + 1;
            ($this->log)(sprintf('customer: %s (password as in the sample data)', $row['email']));
        }
    }

    // ------------------------------------------------------------------ helpers

    /** @return list<array<string, string>> rows of a CSV file below app/code/Magento (or an absolute path) */
    private function csv(string $file): array
    {
        $path = str_starts_with($file, '/') ? $file : $this->dir . '/app/code/Magento/' . $file;
        if (!is_file($path)) {
            return [];
        }
        $handle = fopen($path, 'r');
        // no escape character: the rule JSON in these files has backslashes before quotes
        $header = fgetcsv($handle, null, ',', '"', '');
        $rows = [];
        while (($line = fgetcsv($handle, null, ',', '"', '')) !== false) {
            if ($line === [null]) {
                continue;
            }
            $rows[] = array_combine($header, array_pad(array_slice($line, 0, count($header)), count($header), ''));
        }
        fclose($handle);
        return $rows;
    }

    private function writeCsv(string $file, array $rows): void
    {
        $header = array_values(array_unique(array_merge(...array_map('array_keys', $rows))));
        $handle = fopen($file, 'w');
        fputcsv($handle, $header, ';', '"', '');
        foreach ($rows as $row) {
            fputcsv($handle, array_map(static fn(string $c) => (string)($row[$c] ?? ''), $header), ';', '"', '');
        }
        fclose($handle);
    }

    /** @return list<string> non-empty trimmed lines */
    private static function lines(mixed $value): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/', (string)$value) ?: []), static fn(string $l) => $l !== ''));
    }

    /** "Men/Tops/Jackets" → Men, Men/Tops, Men/Tops/Jackets: listings of a category show the products of its children (Magento "anchor"). */
    private static function withAncestors(string $path): array
    {
        $parts = explode('/', $path);
        $result = [];
        for ($i = 1; $i <= count($parts); $i++) {
            $result[] = implode('/', array_slice($parts, 0, $i));
        }
        return $result;
    }

    /** Text of the sample files: HTML entities (&reg;, &trade;) as characters. */
    private static function text(string $value): string
    {
        return trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private function codeOf(int $uid): string
    {
        return (string)$this->connectionPool->getConnectionForTable(self::ATTRIBUTE)->select(['code'], self::ATTRIBUTE, ['uid' => $uid])->fetchOne();
    }

    /** @return array<string, int> NEW ids → uids */
    private function process(array $datamap): array
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start($datamap, []);
        $dataHandler->process_datamap();
        if ($dataHandler->errorLog !== []) {
            $this->stats['problems'][] = 'DataHandler: ' . implode(' | ', array_slice($dataHandler->errorLog, 0, 5));
        }
        return array_map('intval', $dataHandler->substNEWwithIDs);
    }
}
