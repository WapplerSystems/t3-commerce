<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\ImportExport;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use WapplerSystems\Commerce\Attribute\AttributeDefinitionRepository;
use WapplerSystems\Commerce\ImportExport\ProductExporter;
use WapplerSystems\Commerce\ImportExport\ProductImporter;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;
use WapplerSystems\Commerce\Value\ValueNormalizer;
use WapplerSystems\Commerce\Value\ValueRepository;

/**
 * Product CSV export/import: round trip of the demo catalog, creating/updating products with store and language
 * rows, error reporting of invalid rows, category reuse, image reference, tier prices and delete mode.
 */
final class ProductImportTest extends CommerceTestCase
{
    /** translations are imported for language 1 */
    protected function siteLanguages(): array
    {
        return [...parent::siteLanguages(), ['title' => 'English', 'enabled' => true, 'languageId' => 1, 'base' => '/en/', 'locale' => 'en_US.UTF-8', 'flag' => 'gb']];
    }

    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser();
        // the old script's wrapper made "material" a value per store: store rows of the file set it per store
        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_attribute')
            ->update('tx_wscommerce_domain_model_attribute', ['is_site_scoped' => 1], ['code' => 'material']);
        $this->tmpDir = Environment::getVarPath() . '/tests/' . substr(md5(uniqid('', true)), 0, 8) . '/';
        @mkdir($this->tmpDir, 0775, true);
    }

    /** The script expects a second language on the main site for language row imports. */
    private function createImportFolder(): int
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start(['pages' => ['NEWf' => ['pid' => 1, 'title' => 'Import-Test', 'doktype' => 254]]], []);
        $dataHandler->process_datamap();
        return (int)$dataHandler->substNEWwithIDs['NEWf'];
    }

    private function export(int $pid, string $name): string
    {
        $file = $this->tmpDir . $name;
        $f = fopen($file, 'w');
        $this->get(ProductExporter::class)->export($pid, $f);
        fclose($f);
        return $file;
    }

    private function readCsv(string $file): array
    {
        $h = fopen($file, 'r');
        fread($h, 3); // skip BOM
        $rows = [];
        while (($r = fgetcsv($h, null, ';', '"', '')) !== false) {
            $rows[] = $r;
        }
        fclose($h);
        return $rows;
    }

    private function writeCsv(string $name, array $rows): string
    {
        $file = $this->tmpDir . $name;
        $f = fopen($file, 'w');
        foreach ($rows as $r) {
            fputcsv($f, $r, ';', '"', '');
        }
        fclose($f);
        return $file;
    }

    /** @return array<string, mixed>|false product row excluding deleted */
    private function product(int $pid, string $sku): array|false
    {
        return $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product')
            ->select(['*'], 'tx_wscommerce_domain_model_product', ['pid' => $pid, 'sku' => $sku, 'deleted' => 0, 'sys_language_uid' => 0])
            ->fetchAssociative();
    }

    private function productCount(int $pid): int
    {
        return (int)$this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product')
            ->count('uid', 'tx_wscommerce_domain_model_product', ['pid' => $pid, 'deleted' => 0, 'sys_language_uid' => 0]);
    }

    private function attributeRepository(): AttributeDefinitionRepository
    {
        return new AttributeDefinitionRepository($this->getConnectionPool());
    }

    private function valueRepository(AttributeDefinitionRepository $attrs): ValueRepository
    {
        return new ValueRepository($this->getConnectionPool(), $attrs, new ValueNormalizer(), $this->get(Context::class));
    }

    #[Test]
    public function exportImportRoundTrip(): void
    {
        $folder = $this->createImportFolder();
        $importer = $this->get(ProductImporter::class);
        $categoriesBefore = (int)$this->getConnectionPool()->getConnectionForTable('sys_category')
            ->count('uid', 'sys_category', ['deleted' => 0]);

        $a = $this->export(self::$demo['folder'], 'a.csv');
        $rowsA = $this->readCsv($a);
        self::assertSame(['sku', 24], [$rowsA[0][0], count($rowsA) - 1], 'export: header + 24 products');

        $r = $importer->import($a, $folder, true);
        self::assertSame([24, [], 0], [$r->created, $r->messages(), $this->productCount($folder)], 'dry run: 24 to create, no errors, nothing written');

        $r = $importer->import($a, $folder);
        self::assertSame([24, 0, []], [$r->created, $r->updated, $r->messages()], 'import: 24 created, no errors');

        self::assertSame($categoriesBefore, (int)$this->getConnectionPool()->getConnectionForTable('sys_category')
            ->count('uid', 'sys_category', ['deleted' => 0]), 'no categories created (paths matched)');

        $rowsB = $this->readCsv($this->export($folder, 'b.csv'));
        $slug = array_search('slug', $rowsA[0], true);
        $strip = fn(array $rows) => array_map(function ($r) use ($slug) {
            unset($r[$slug]);
            return $r;
        }, $rows);
        $diff = [];
        $bySku = fn(array $rows) => array_column(
            array_map(fn($r) => ['k' => $r[0] . '|' . $r[1] . '|' . $r[2], 'r' => $r], $rows),
            'r',
            'k'
        );
        $ia = $bySku($strip($rowsA));
        $ib = $bySku($strip($rowsB));
        foreach ($ia as $k => $r) {
            foreach ($r as $i => $cell) {
                if (($ib[$k][$i] ?? '<missing>') !== $cell) {
                    $diff[] = "$k {$rowsA[0][$i]}: '" . $cell . "' → '" . ($ib[$k][$i] ?? '<missing>') . "'";
                }
            }
        }
        self::assertSame([[], count($ia)], [$diff, count($ib)], 'round trip: re-export equals the export (slugs aside)');

        $r = $importer->import($a, $folder);
        self::assertSame([0, 24, []], [$r->created, $r->updated, $r->messages()], 'same file again: 24 updated, nothing created');
        self::assertSame(24, $this->productCount($folder), 'still 24 products');
    }

    #[Test]
    public function changesAndStoreLanguageRows(): void
    {
        $folder = $this->createImportFolder();
        $importer = $this->get(ProductImporter::class);

        $a = $this->export(self::$demo['folder'], 'a.csv');
        $importer->import($a, $folder);
        $rowsA = $this->readCsv($a);
        $h = $rowsA[0];
        $row = fn(array $cells) => array_map(fn($col) => $cells[$col] ?? '', $h);

        // Create a real file so the image reference has a FAL object to point to.
        $storageUid = $this->get(StorageRepository::class)->getDefaultStorage()->getUid();
        $imageFile = Environment::getPublicPath() . '/fileadmin/Images/861748.jpg';
        @mkdir(dirname($imageFile), 0775, true);
        file_put_contents($imageFile, base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+Qr7YAAAAASUVORK5CYII='
        ));
        $imageRef = $storageUid . ':/Images/861748.jpg';

        $f = $this->writeCsv('c.csv', [
            $h,
            $row([
                'sku' => 'DEMO-TASSE-01',
                'price' => '15.9',
                'special_price' => '__EMPTY__',
                'material' => 'Porzellan fein',
                'farbe' => 'Rot',
                'images' => $imageRef,
                'tier_prices' => '5:13.5|1:10%@Händler (Demo)#main',
                'related_skus' => 'DEMO-FILTER-04',
            ]),
            $row([
                'sku' => 'NEU-1',
                'title' => 'Neues Produkt',
                'price' => '9.99',
                'attribute_set' => 'Zubehör',
                'categories' => 'Zubehör/Import-Neu',
                'stock' => '3',
                'material' => 'Holz',
            ]),
            $row(['sku' => 'NEU-1', 'store' => 'main', 'price' => '10.5', 'material' => 'Holz (CH)']),
            $row(['sku' => 'DEMO-TASSE-01', 'language' => '1', 'title' => 'Espresso cup', 'material' => 'Porcelain']),
        ]);

        $r = $importer->import($f, $folder);
        self::assertSame(
            [1, 1, 1, 1, []],
            [$r->created, $r->updated, $r->storeRows, $r->languageRows, $r->messages()],
            'changes: 1 created, 1 updated, 1 store row, 1 language row'
        );

        $t = $this->product($folder, 'DEMO-TASSE-01');
        self::assertSame(['15.9000', null], [$t['price'], $t['special_price']], 'price set, special price cleared');

        $attrs = $this->attributeRepository();
        $values = $this->valueRepository($attrs);
        $v = $values->findExact((int)$t['uid']);
        self::assertSame(
            ['Porzellan fein', 1],
            [$v[$attrs->get('material')->uid], count((array)$v[$attrs->get('farbe')->uid])],
            'values: material text, farbe option'
        );

        self::assertSame(
            1,
            (int)$this->getConnectionPool()->getConnectionForTable('sys_file_reference')->count(
                'uid',
                'sys_file_reference',
                ['tablenames' => 'tx_wscommerce_domain_model_product', 'fieldname' => 'images', 'uid_foreign' => $t['uid'], 'deleted' => 0]
            ),
            'image referenced'
        );

        $tiers = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_tierprice')
            ->select(['min_qty', 'value', 'value_type', 'customer_group', 'site'], 'tx_wscommerce_domain_model_tierprice', ['product' => $t['uid'], 'deleted' => 0], [], ['min_qty' => 'ASC'])
            ->fetchAllAssociative();
        self::assertSame(
            [2, 'discount', 'main', true, '13.5000'],
            [count($tiers), $tiers[0]['value_type'], $tiers[0]['site'], (int)$tiers[0]['customer_group'] > 0, $tiers[1]['value']],
            'tier prices replaced (2, one with group + store)'
        );

        self::assertSame(
            [(int)$this->product($folder, 'DEMO-FILTER-04')['uid']],
            array_map('intval', $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_productlink')
                ->select(['linked_product'], 'tx_wscommerce_domain_model_productlink', ['product' => $t['uid'], 'link_type' => 'related', 'deleted' => 0])
                ->fetchFirstColumn()),
            'related replaced by one link'
        );

        $tr = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product')
            ->select(['title'], 'tx_wscommerce_domain_model_product', ['l10n_parent' => $t['uid'], 'sys_language_uid' => 1, 'deleted' => 0])
            ->fetchAssociative();
        self::assertSame(
            ['Espresso cup', 'Porcelain'],
            [$tr['title'] ?? null, $values->findExact((int)$t['uid'], 1)[$attrs->get('material')->uid] ?? null],
            'translation created, translated value'
        );

        $n = $this->product($folder, 'NEU-1');
        self::assertSame(
            [$folder, 3, 1],
            [
                (int)$n['pid'],
                (int)$n['stock'],
                (int)$this->getConnectionPool()->getConnectionForTable('sys_category')
                    ->count('uid', 'sys_category', ['title' => 'Import-Neu', 'deleted' => 0, 'pid' => $folder]),
            ],
            'new product: pid, set, stock, category path created below Zubehör'
        );

        $sp = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_siteprice')
            ->select(['price'], 'tx_wscommerce_domain_model_siteprice', ['product' => $n['uid'], 'site' => 'main', 'deleted' => 0])
            ->fetchOne();
        self::assertSame(
            ['10.5000', 'Holz (CH)'],
            [$sp, $values->findExact((int)$n['uid'], 0, 'main')[$attrs->get('material')->uid] ?? null],
            'store row: store price + store value'
        );

        $rowsC = $this->readCsv($this->export($folder, 'c2.csv'));
        $skus = array_map(fn($r) => $r[0] . '|' . $r[1] . '|' . $r[2], $rowsC);
        self::assertSame(
            [true, true],
            [in_array('NEU-1|main|', $skus, true), in_array('DEMO-TASSE-01||1', $skus, true)],
            'export carries store and language rows'
        );
    }

    #[Test]
    public function errorReporting(): void
    {
        $folder = $this->createImportFolder();
        $importer = $this->get(ProductImporter::class);

        $a = $this->export(self::$demo['folder'], 'a.csv');
        $importer->import($a, $folder);
        $rowsA = $this->readCsv($a);
        $h = $rowsA[0];
        $row = fn(array $cells) => array_map(fn($col) => $cells[$col] ?? '', $h);

        $f = $this->writeCsv('d.csv', [
            $h,
            $row(['sku' => 'DEMO-TASSE-01', 'farbe' => 'Lila']),
            $row(['sku' => 'NEU-2', 'title' => 'X', 'attribute_set' => 'Gibtsnicht']),
            $row(['sku' => 'NEU-3', 'title' => 'Y', 'price' => 'abc']),
            $row(['sku' => 'NEU-4', 'title' => 'Z', 'parent_sku' => 'NIX']),
            $row(['sku' => 'NEU-5', 'title' => 'Gut', 'price' => '1']),
            $row(['sku' => 'NEU-5', 'title' => 'Doppelt']),
            $row(['sku' => 'NEU-5', 'store' => 'main', 'title' => 'Titel im Store']),
            $row(['sku' => 'NEU-5', 'language' => '1', 'farbe' => 'Rot']),
            $row(['sku' => 'NEU-6']),
        ]);

        $r = $importer->import($f, $folder, true);
        $lines = array_keys($r->errors);
        sort($lines);
        self::assertSame([2, 3, 4, 5, 7, 8, 9, 10], $lines, 'dry run reports lines 2,3,4,5,7,8,9,10');
        self::assertSame(false, $this->product($folder, 'NEU-5'), 'dry run wrote nothing');

        $r = $importer->import($f, $folder);
        $lines = array_keys($r->errors);
        sort($lines);
        self::assertSame(
            [[2, 3, 4, 5, 7, 8, 9, 10], 1, true, false],
            [$lines, $r->created, (bool)$this->product($folder, 'NEU-5'), $this->product($folder, 'NEU-4')],
            'import: same problems, only the good row is created'
        );

        $attrs = $this->attributeRepository();
        $values = $this->valueRepository($attrs);
        $t = $this->product($folder, 'DEMO-TASSE-01');
        self::assertSame(
            1,
            count((array)$values->findExact((int)$t['uid'])[$attrs->get('farbe')->uid]),
            'row with bad option left the product unchanged'
        );

        $bad = $this->writeCsv('e.csv', [['sku', 'gibtsnicht']]);
        self::assertSame([1], array_keys($importer->import($bad, $folder)->errors), 'unknown column refused before any row');
    }

    #[Test]
    public function deleteMode(): void
    {
        $folder = $this->createImportFolder();
        $importer = $this->get(ProductImporter::class);

        $a = $this->export(self::$demo['folder'], 'a.csv');
        $rowsA = $this->readCsv($a);
        $h = $rowsA[0];
        $row = fn(array $cells) => array_map(fn($col) => $cells[$col] ?? '', $h);

        $create = $this->writeCsv('create-2.csv', [
            $h,
            $row(['sku' => 'NEU-1', 'title' => 'Neues Produkt', 'price' => '9.99', 'attribute_set' => 'Zubehör', 'categories' => 'Zubehör/Import-Neu', 'stock' => '3', 'material' => 'Holz']),
            $row(['sku' => 'NEU-5', 'title' => 'Gut', 'price' => '1']),
        ]);
        $r = $importer->import($create, $folder);
        self::assertSame(2, $r->created, 'two products created for delete test');
        self::assertNotNull($this->product($folder, 'NEU-1'), 'NEU-1 exists');
        self::assertNotNull($this->product($folder, 'NEU-5'), 'NEU-5 exists');

        $f = $this->writeCsv('f.csv', [['sku'], ['NEU-1'], ['NEU-5'], ['NIX']]);
        $r = $importer->import($f, $folder, false, 'delete');
        self::assertSame(
            [2, [4], false],
            [$r->deleted, array_keys($r->errors), $this->product($folder, 'NEU-1')],
            'delete: 2 deleted, unknown SKU reported'
        );
    }
}