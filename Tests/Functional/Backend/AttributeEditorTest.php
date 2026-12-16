<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Backend;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Backend\Form\FormDataCompiler;
use TYPO3\CMS\Backend\Form\FormDataGroup\TcaDatabaseRecord;
use TYPO3\CMS\Backend\Routing\Router;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Site\SiteFinder;
use WapplerSystems\Commerce\Backend\Form\AttributeFieldNames as F;
use WapplerSystems\Commerce\Store\StoreSites;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;
use WapplerSystems\Commerce\Value\ValueRepository;

/**
 * Attribute values saved through the DataHandler (virtual fields of the product form):
 * creating products with values, clearing and history, validation, store-scoped values,
 * TCA form rendering for default and translated records.
 */
final class AttributeEditorTest extends CommerceTestCase
{
    private int $materialUid;
    private int $weightUid;
    private int $launchUid;
    private int $contentUid;
    private int $dishwasherUid;
    private int $colorUid;
    private int $colorOptionUid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser('de'); // error messages are checked in German
        $this->loadAttributeUids();
        // The script sets this before any service caches the definitions.
        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_attribute')
            ->update('tx_wscommerce_domain_model_attribute', ['is_site_scoped' => 1], ['uid' => $this->materialUid]);
    }

    private function loadAttributeUids(): void
    {
        $this->materialUid = $this->attributeUid('Material');
        $this->weightUid = $this->attributeUid('Gewicht');
        $this->launchUid = $this->attributeUid('Markteinführung');
        $this->contentUid = $this->attributeUid('Inhalt');
        $this->dishwasherUid = $this->attributeUid('Spülmaschinenfest');
        $this->colorUid = $this->attributeUid('Farbe');

        $optionUid = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_attributeoption')
            ->select(['uid'], 'tx_wscommerce_domain_model_attributeoption', [
                'attribute' => $this->colorUid,
                'label' => 'Blau',
                'sys_language_uid' => 0,
                'deleted' => 0,
            ])->fetchOne();
        self::assertNotFalse($optionUid, 'Blue option not found');
        $this->colorOptionUid = (int)$optionUid;
    }

    private function attributeUid(string $label): int
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_attribute');
        $qb = $connection->createQueryBuilder();
        $qb->select('uid')
            ->from('tx_wscommerce_domain_model_attribute')
            ->where($qb->expr()->eq('label', $qb->createNamedParameter($label)))
            ->andWhere($qb->expr()->eq('sys_language_uid', 0))
            ->setMaxResults(1);
        $uid = $qb->executeQuery()->fetchOne();
        self::assertNotFalse($uid, 'Attribute not found: ' . $label);
        return (int)$uid;
    }

    private function productTemplate(): array
    {
        $tpl = $this->row('tx_wscommerce_domain_model_product', [
            'sku' => 'DEMO-TASSE-01',
            'sys_language_uid' => 0,
            'deleted' => 0,
        ]);
        self::assertIsArray($tpl, 'demo product template exists');
        return $tpl;
    }

    /**
     * Runs DataHandler and returns the error log and the NEW id substitution.
     *
     * @param array<string, mixed> $data
     * @return array{errors: string, subst: array<string, string>}
     */
    private function runDataHandler(array $data): array
    {
        $dh = $this->get(DataHandler::class);
        $dh->start($data, []);
        $dh->process_datamap();
        return [
            'errors' => implode(' | ', $dh->errorLog),
            'subst' => $dh->substNEWwithIDs,
        ];
    }

    /**
     * Creates a new product like the script's initial DataHandler call.
     */
    private function createProduct(): int
    {
        $tpl = $this->productTemplate();
        $sku = 'ED-' . strtoupper(bin2hex(random_bytes(2)));

        $result = $this->runDataHandler([
            'tx_wscommerce_domain_model_product' => [
                'NEW1' => [
                    'pid' => $tpl['pid'],
                    'product_type' => 'simple',
                    'title' => "Editor $sku",
                    'sku' => $sku,
                    'attribute_set' => $tpl['attribute_set'],
                    'price' => '10',
                    'hidden' => 1,
                    F::general($this->materialUid) => 'Glas',
                    F::general($this->weightUid) => '200',
                    F::general($this->launchUid) => '2026-03-01T00:00:00Z',
                    F::general($this->contentUid) => '90.5',
                    F::general($this->dishwasherUid) => '0',
                    F::general($this->colorUid) => (string)$this->colorOptionUid,
                ],
            ],
        ]);

        $uid = (int)($result['subst']['NEW1'] ?? 0);
        if ($uid <= 0) {
            self::fail('could not create product: ' . $result['errors']);
        }
        return $uid;
    }

    /**
     * Creates the product and performs the first update (material becomes 'Glas matt',
     * weight and color are cleared) like the script before the later checks.
     */
    private function createProductWithMaterialGlasMatt(): int
    {
        $uid = $this->createProduct();
        $this->runDataHandler([
            'tx_wscommerce_domain_model_product' => [
                $uid => [
                    F::general($this->weightUid) => null,
                    F::general($this->colorUid) => '',
                    F::general($this->materialUid) => 'Glas matt',
                ],
            ],
        ]);
        return $uid;
    }

    #[Test]
    public function createProductWithAllAttributeValues(): void
    {
        $uid = $this->createProduct();
        $values = $this->get(ValueRepository::class);
        $v = $values->findForProduct($uid);

        self::assertSame(
            ['Glas', 200, '2026-03-01', '90.5', false, $this->colorOptionUid],
            [
                $v[$this->materialUid] ?? null,
                $v[$this->weightUid] ?? null,
                ($v[$this->launchUid] ?? null)?->format('Y-m-d'),
                $v[$this->contentUid] ?? null,
                $v[$this->dishwasherUid] ?? null,
                $v[$this->colorUid] ?? null,
            ],
            'values of the new product'
        );

        $productRow = $this->row('tx_wscommerce_domain_model_product', ['uid' => $uid]);
        self::assertSame(
            true,
            !array_key_exists(F::general($this->materialUid), $productRow),
            'virtual fields not in the record'
        );
    }

    #[Test]
    public function updateClearsValuesAndWritesHistory(): void
    {
        $uid = $this->createProduct();
        $this->runDataHandler([
            'tx_wscommerce_domain_model_product' => [
                $uid => [
                    F::general($this->weightUid) => null,
                    F::general($this->colorUid) => '',
                    F::general($this->materialUid) => 'Glas matt',
                ],
            ],
        ]);

        $values = $this->get(ValueRepository::class);
        $v = $values->findForProduct($uid);
        self::assertSame(
            [null, null, 'Glas matt'],
            [
                $v[$this->weightUid] ?? null,
                $v[$this->colorUid] ?? null,
                $v[$this->materialUid] ?? null,
            ],
            'cleared values removed, text changed'
        );

        $historyCount = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_value_history')
            ->count('*', 'tx_wscommerce_value_history', ['product' => $uid]);
        self::assertSame(true, $historyCount > 0, 'history written');
    }

    #[Test]
    public function invalidNumberRefusesWholeCall(): void
    {
        $uid = $this->createProductWithMaterialGlasMatt();
        $values = $this->get(ValueRepository::class);

        $result = $this->runDataHandler([
            'tx_wscommerce_domain_model_product' => [
                $uid => [
                    F::general($this->weightUid) => '12abc',
                    F::general($this->materialUid) => 'Steingut',
                ],
            ],
        ]);

        self::assertSame(
            'Glas matt',
            $values->findForProduct($uid)[$this->materialUid] ?? null,
            'invalid number: whole call refused'
        );
        self::assertSame(
            true,
            str_contains($result['errors'], 'Gewicht') || str_contains($result['errors'], 'gewicht'),
            'error message names the attribute'
        );
    }

    #[Test]
    public function requiredAttributeCannotBeEmptied(): void
    {
        $uid = $this->createProductWithMaterialGlasMatt();
        $values = $this->get(ValueRepository::class);

        $result = $this->runDataHandler([
            'tx_wscommerce_domain_model_product' => [
                $uid => [
                    F::general($this->materialUid) => '',
                ],
            ],
        ]);

        self::assertSame(
            ['Glas matt', true],
            [
                $values->findForProduct($uid)[$this->materialUid] ?? null,
                str_contains($result['errors'], 'erforderlich'),
            ],
            'required attribute cannot be emptied'
        );
    }

    #[Test]
    public function storeValuesAreScopedAndGlobalAttributeStoreRefused(): void
    {
        $uid = $this->createProductWithMaterialGlasMatt();
        $values = $this->get(ValueRepository::class);

        $this->runDataHandler([
            'tx_wscommerce_domain_model_product' => [
                $uid => [
                    F::store($this->materialUid, 'main') => 'Kristallglas',
                ],
            ],
        ]);
        self::assertSame(
            ['Kristallglas', 'Glas matt'],
            [
                $values->findForProduct($uid, 0, 'main')[$this->materialUid] ?? null,
                $values->findForProduct($uid, 0, '')[$this->materialUid] ?? null,
            ],
            'store value saved'
        );

        $this->runDataHandler([
            'tx_wscommerce_domain_model_product' => [
                $uid => [
                    F::store($this->materialUid, 'main') => null,
                ],
            ],
        ]);
        self::assertSame(
            'Glas matt',
            $values->findForProduct($uid, 0, 'main')[$this->materialUid] ?? null,
            'store value removed (use general)'
        );

        $result = $this->runDataHandler([
            'tx_wscommerce_domain_model_product' => [
                $uid => [
                    F::store($this->weightUid, 'main') => '5',
                ],
            ],
        ]);
        self::assertSame(
            true,
            str_contains($result['errors'], 'Store'),
            'store value for a global attribute refused'
        );
    }

    #[Test]
    public function formDataForProduct(): void
    {
        $uid = $this->createProductWithMaterialGlasMatt();

        $req = (new ServerRequest('https://shop.example.com/typo3/'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('normalizedParams', NormalizedParams::createFromServerParams([
                'HTTPS' => 'on',
                'HTTP_HOST' => 'shop.example.com',
                'SCRIPT_NAME' => '/typo3/index.php',
            ]))
            ->withAttribute('route', $this->get(Router::class)->getRoute('record_edit'));
        $GLOBALS['TYPO3_REQUEST'] = $req;

        $form = $this->get(FormDataCompiler::class)->compile(
            [
                'request' => $req,
                'tableName' => 'tx_wscommerce_domain_model_product',
                'vanillaUid' => $uid,
                'command' => 'edit',
            ],
            $this->get(TcaDatabaseRecord::class)
        );

        $showitem = $form['processedTca']['types']['simple']['showitem'];
        $pattern = '/^--div--;core\.form\.tabs:general.*--div--;Allgemein, ' .
            preg_quote(F::general($this->materialUid), '/') . ', ' .
            preg_quote(F::general($this->weightUid), '/') . ', ' .
            preg_quote(F::general($this->launchUid), '/') . ', --div--;Eigenschaften, ' .
            preg_quote(F::general($this->contentUid), '/') . ', ' .
            preg_quote(F::general($this->dishwasherUid), '/') . ', --div--;Variante, ' .
            preg_quote(F::general($this->colorUid), '/') . '/';
        self::assertSame(true, (bool)preg_match($pattern, $showitem), 'group tabs of the set');
        $position = static fn(string $needle) => strpos($showitem, $needle);
        self::assertTrue($position('product.tab.inventory') < $position('--div--;Allgemein, ') && $position('--div--;Allgemein, ') < $position('product.tab.media'), 'after prices and stock, before the images');

        $storeSites = new StoreSites($this->get(SiteFinder::class));
        self::assertSame(count($storeSites->all()), substr_count($showitem, 'Store:'), 'store tab per site');

        $storeField = F::store($this->materialUid, 'main');
        self::assertSame(
            ['Glas matt', 'useOrOverridePlaceholder'],
            [
                $form['processedTca']['columns'][$storeField]['config']['placeholder'] ?? null,
                $form['processedTca']['columns'][$storeField]['config']['mode'] ?? null,
            ],
            'store field: placeholder = general value'
        );

        self::assertSame(
            true,
            $form['processedTca']['columns'][F::general($this->materialUid)]['config']['required'] ?? false,
            'required marked'
        );

        $date = $form['databaseRow'][F::general($this->launchUid)] ?? null;
        $dateValue = $date instanceof \DateTimeInterface ? $date->format('Y-m-d') : $date;
        self::assertSame('2026-03-01', $dateValue, 'date shown');
    }

    #[Test]
    public function translationFormOnlyTranslatableAttributesAndSaves(): void
    {
        $uid = $this->createProductWithMaterialGlasMatt();

        $req = (new ServerRequest('https://shop.example.com/typo3/'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('normalizedParams', NormalizedParams::createFromServerParams([
                'HTTPS' => 'on',
                'HTTP_HOST' => 'shop.example.com',
                'SCRIPT_NAME' => '/typo3/index.php',
            ]))
            ->withAttribute('route', $this->get(Router::class)->getRoute('record_edit'));
        $GLOBALS['TYPO3_REQUEST'] = $req;

        $productRow = $this->row('tx_wscommerce_domain_model_product', ['uid' => $uid]);
        unset($productRow['uid']);
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product');
        $translationRow = array_merge($productRow, [
            'sys_language_uid' => 1,
            'l10n_parent' => $uid,
            'l10n_source' => $uid,
            'title' => "Editor $uid EN",
        ]);
        $connection->insert('tx_wscommerce_domain_model_product', $translationRow);
        $tuid = (int)$connection->lastInsertId();

        $tform = $this->get(FormDataCompiler::class)->compile(
            [
                'request' => $req,
                'tableName' => 'tx_wscommerce_domain_model_product',
                'vanillaUid' => $tuid,
                'command' => 'edit',
            ],
            $this->get(TcaDatabaseRecord::class)
        );

        $cols = array_values(array_filter(
            array_keys($tform['processedTca']['columns']),
            static fn(string $k): bool => str_starts_with($k, 'tx_wscattr_') && !str_contains($k, '_s')
        ));
        self::assertSame([F::general($this->materialUid)], $cols, 'translation: only translatable attributes');

        $rowValue = array_key_exists(F::general($this->materialUid), $tform['databaseRow'])
            ? $tform['databaseRow'][F::general($this->materialUid)]
            : 'x';
        self::assertSame(
            ['Glas matt', null],
            [
                $tform['processedTca']['columns'][F::general($this->materialUid)]['config']['placeholder'] ?? null,
                $rowValue,
            ],
            'translation: placeholder = default value'
        );

        $this->runDataHandler([
            'tx_wscommerce_domain_model_product' => [
                $tuid => [
                    F::general($this->materialUid) => 'Matt glass',
                ],
            ],
        ]);

        $values = $this->get(ValueRepository::class);
        self::assertSame(
            ['Matt glass', 'Glas matt'],
            [
                $values->findForProduct($uid, 1)[$this->materialUid] ?? null,
                $values->findForProduct($uid, 0)[$this->materialUid] ?? null,
            ],
            'translation saved as language 1'
        );
    }
}