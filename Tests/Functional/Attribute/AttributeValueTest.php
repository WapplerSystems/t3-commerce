<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Tests\Functional\Attribute;

use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use WapplerSystems\Commerce\Attribute\AttributeDefinitionRepository;
use WapplerSystems\Commerce\Hooks\DataHandlerValueHook;
use WapplerSystems\Commerce\Tests\Functional\CommerceTestCase;
use WapplerSystems\Commerce\Value\Exception\ValueValidationFailedException;
use WapplerSystems\Commerce\Value\ValueRepository;

/**
 * ValueRepository and DataHandler hook: saving, reading, normalizing, translating, validating, bulk reads,
 * copying/deleting, orphan cleanup, attribute type changes and option deletion.
 */
final class AttributeValueTest extends CommerceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser();
    }

    private function makeDataHandler(array $data = [], array $cmd = []): DataHandler
    {
        $dh = GeneralUtility::makeInstance(DataHandler::class);
        $dh->start($data, $cmd);
        if ($data !== []) {
            $dh->process_datamap();
        }
        if ($cmd !== []) {
            $dh->process_cmdmap();
        }
        if ($dh->errorLog !== []) {
            $this->fail('DataHandler errors: ' . implode(' | ', $dh->errorLog));
        }
        return $dh;
    }

    /**
     * Creates the test attributes and options exactly like the throwaway script and resets the definition cache.
     *
     * @return array{attr: array<string, int>, options: array<string, int>}
     */
    private function createTestAttributes(): array
    {
        $pid = self::$demo['folder'];
        $data = [
            'tx_wscommerce_domain_model_attribute' => [
                'NEW1' => ['pid' => $pid, 'code' => 'vt_material', 'label' => 'vt_material', 'frontend_input' => 'text', 'is_translatable' => 1],
                'NEW2' => ['pid' => $pid, 'code' => 'vt_beschreibung', 'label' => 'vt_beschreibung', 'frontend_input' => 'textarea', 'is_translatable' => 1],
                'NEW3' => ['pid' => $pid, 'code' => 'vt_jahr', 'label' => 'vt_jahr', 'frontend_input' => 'number'],
                'NEW4' => ['pid' => $pid, 'code' => 'vt_gewicht', 'label' => 'vt_gewicht', 'frontend_input' => 'decimal'],
                'NEW5' => ['pid' => $pid, 'code' => 'vt_eunorm', 'label' => 'vt_eunorm', 'frontend_input' => 'boolean'],
                'NEW6' => ['pid' => $pid, 'code' => 'vt_pruefdatum', 'label' => 'vt_pruefdatum', 'frontend_input' => 'date'],
                'NEW7' => ['pid' => $pid, 'code' => 'vt_farben', 'label' => 'vt_farben', 'frontend_input' => 'multiselect', 'options' => 'NEWo1,NEWo2,NEWo3'],
            ],
            'tx_wscommerce_domain_model_attributeoption' => [
                'NEWo1' => ['pid' => $pid, 'label' => 'Gelb'],
                'NEWo2' => ['pid' => $pid, 'label' => 'Grün'],
                'NEWo3' => ['pid' => $pid, 'label' => 'Schwarz'],
            ],
        ];
        $dh = $this->makeDataHandler($data);
        $u = $dh->substNEWwithIDs;
        $attr = [
            'vt_material' => (int)$u['NEW1'],
            'vt_beschreibung' => (int)$u['NEW2'],
            'vt_jahr' => (int)$u['NEW3'],
            'vt_gewicht' => (int)$u['NEW4'],
            'vt_eunorm' => (int)$u['NEW5'],
            'vt_pruefdatum' => (int)$u['NEW6'],
            'vt_farben' => (int)$u['NEW7'],
        ];
        $options = [
            'Gelb' => (int)$u['NEWo1'],
            'Gruen' => (int)$u['NEWo2'],
            'Schwarz' => (int)$u['NEWo3'],
        ];
        $this->get(AttributeDefinitionRepository::class)->reset();
        return ['attr' => $attr, 'options' => $options];
    }

    private function farbeOptionUid(string $label = 'Rot'): int
    {
        $definition = $this->get(AttributeDefinitionRepository::class)->get('farbe');
        return (int)$this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_attributeoption')
            ->select(['uid'], 'tx_wscommerce_domain_model_attributeoption', ['attribute' => $definition->uid, 'label' => $label])
            ->fetchOne();
    }

    /**
     * Saves the exact initial value set from the throwaway script on a product.
     * Returns the change list (used by the first test).
     */
    private function seedInitialValues(ValueRepository $repo, int $productUid, array $attr, array $options, int $farbeOption): array
    {
        return $repo->save($productUid, [
            'vt_material' => '  Polyamid ',
            'vt_beschreibung' => "Zeile 1\nZeile 2",
            'vt_jahr' => '2024',
            'vt_gewicht' => 1.25,
            'vt_eunorm' => true,
            'vt_pruefdatum' => '2026-12-07 15:30',
            'vt_farben' => [$options['Schwarz'], (string)$options['Gelb']],
            'farbe' => $farbeOption,
        ]);
    }

    #[Test]
    public function saveAndReadValues(): void
    {
        $attrs = $this->createTestAttributes();
        $attr = $attrs['attr'];
        $options = $attrs['options'];
        $farbeOption = $this->farbeOptionUid('Rot');
        $productUid = $this->productUid('DEMO-SERVICE');
        $repo = $this->get(ValueRepository::class);
        $defs = $this->get(AttributeDefinitionRepository::class);

        $changes = $this->seedInitialValues($repo, $productUid, $attr, $options, $farbeOption);
        self::assertSame(8, count($changes), 'changes count on first save');

        $v = $repo->findForProduct($productUid);
        $uid = fn(string $code) => $defs->get($code)->uid;
        self::assertSame('Polyamid', $v[$uid('vt_material')], 'varchar trimmed');
        self::assertSame("Zeile 1\nZeile 2", $v[$uid('vt_beschreibung')], 'text');
        self::assertSame(2024, $v[$uid('vt_jahr')], 'int');
        self::assertSame(true, is_int($v[$uid('vt_jahr')]), 'int is int');
        self::assertSame('1.25', $v[$uid('vt_gewicht')], 'decimal canonical');
        self::assertSame(true, $v[$uid('vt_eunorm')], 'boolean');
        self::assertSame('2026-12-07 00:00:00', $v[$uid('vt_pruefdatum')]->format('Y-m-d H:i:s'), 'date only midnight');
        self::assertSame([$options['Schwarz'], $options['Gelb']], $v[$uid('vt_farben')], 'multiselect order kept');
        self::assertSame($farbeOption, $v[$uid('farbe')], 'select single');

        self::assertSame([], $repo->save($productUid, ['vt_gewicht' => '1.250', 'vt_jahr' => 2024, 'vt_farben' => [$options['Schwarz'], $options['Gelb']]]), 'no-op save');
        $changes = $repo->save($productUid, ['vt_farben' => [$options['Gelb'], $options['Gruen']], 'vt_eunorm' => false]);
        self::assertSame(['old' => [$options['Schwarz'], $options['Gelb']], 'new' => [$options['Gelb'], $options['Gruen']]], $changes[$uid('vt_farben')], 'change old/new multiselect');
        self::assertSame(false, $repo->findForProduct($productUid)[$uid('vt_eunorm')], 'boolean false stored, not removed');
    }

    #[Test]
    public function languageFallbackAndTranslation(): void
    {
        $attrs = $this->createTestAttributes();
        $attr = $attrs['attr'];
        $options = $attrs['options'];
        $farbeOption = $this->farbeOptionUid('Rot');
        $productUid = $this->productUid('DEMO-SERVICE');
        $repo = $this->get(ValueRepository::class);
        $defs = $this->get(AttributeDefinitionRepository::class);
        $this->seedInitialValues($repo, $productUid, $attr, $options, $farbeOption);

        $uid = fn(string $code) => $defs->get($code)->uid;

        $repo->save($productUid, ['vt_material' => 'Polyamide'], 1);
        self::assertSame('Polyamide', $repo->findForProduct($productUid, 1)[$uid('vt_material')], 'lang 1 translated');
        self::assertSame("Zeile 1\nZeile 2", $repo->findForProduct($productUid, 1)[$uid('vt_beschreibung')], 'lang 1 falls back for untranslated');
        self::assertSame(2024, $repo->findForProduct($productUid, 1)[$uid('vt_jahr')], 'lang 1 non-translatable from 0');
        self::assertSame('Polyamid', $repo->findForProduct($productUid)[$uid('vt_material')], 'lang 0 unaffected');

        $repo->save($productUid, ['vt_material' => null], 1);
        self::assertSame('Polyamid', $repo->findForProduct($productUid, 1)[$uid('vt_material')], 'removing translation falls back');
    }

    #[Test]
    public function validationReportsAllErrorsAndWritesNothing(): void
    {
        $attrs = $this->createTestAttributes();
        $attr = $attrs['attr'];
        $options = $attrs['options'];
        $farbeOption = $this->farbeOptionUid('Rot');
        $secondFarbeOption = $this->farbeOptionUid('Blau');
        $productUid = $this->productUid('DEMO-SERVICE');
        $repo = $this->get(ValueRepository::class);
        $defs = $this->get(AttributeDefinitionRepository::class);
        $this->seedInitialValues($repo, $productUid, $attr, $options, $farbeOption);

        $uid = fn(string $code) => $defs->get($code)->uid;

        $caught = false;
        try {
            $repo->save($productUid, [
                'vt_material' => str_repeat('x', 256),
                'vt_jahr' => '12.5',
                'vt_gewicht' => '1,5',
                'vt_pruefdatum' => 'kein Datum',
                'farbe' => [$farbeOption, $secondFarbeOption],
                'vt_farben' => [99999],
                'gibtsnicht' => 1,
                'vt_eunorm' => 'ja',
            ]);
        } catch (ValueValidationFailedException $e) {
            $caught = true;
            $reasons = array_map(fn($x) => $x->reason, $e->errors);
            ksort($reasons);
            self::assertSame([
                'farbe' => 'multiple_not_allowed',
                'gibtsnicht' => 'unknown_attribute',
                'vt_eunorm' => 'not_boolean',
                'vt_farben' => 'unknown_option',
                'vt_gewicht' => 'not_numeric',
                'vt_jahr' => 'not_integer',
                'vt_material' => 'too_long',
                'vt_pruefdatum' => 'invalid_date',
            ], $reasons, 'validation reasons');
        }
        self::assertTrue($caught, 'validation throws');

        $caught = false;
        try {
            $repo->save($productUid, ['vt_jahr' => 1], 1);
        } catch (ValueValidationFailedException $e) {
            $caught = true;
            self::assertSame('not_translatable', $e->errors['vt_jahr']->reason, 'non-translatable in lang 1');
        }
        self::assertTrue($caught, 'non-translatable in lang 1 throws');

        $caught = false;
        try {
            $repo->save($productUid, ['farbe' => $farbeOption], 1);
        } catch (ValueValidationFailedException $e) {
            $caught = true;
            self::assertSame('not_translatable', $e->errors['farbe']->reason, 'option in lang 1');
        }
        self::assertTrue($caught, 'option in lang 1 throws');

        $caught = false;
        try {
            $repo->save($productUid, ['vt_jahr' => '99999999999']);
        } catch (ValueValidationFailedException $e) {
            $caught = true;
            self::assertSame('out_of_range', $e->errors['vt_jahr']->reason, 'int overflow');
        }
        self::assertTrue($caught, 'overflow throws');

        self::assertSame('Polyamid', $repo->findForProduct($productUid)[$uid('vt_material')], 'nothing written after failures');
    }

    #[Test]
    public function outerTransactionRollbackUndoesNestedSave(): void
    {
        $attrs = $this->createTestAttributes();
        $attr = $attrs['attr'];
        $options = $attrs['options'];
        $farbeOption = $this->farbeOptionUid('Rot');
        $productUid = $this->productUid('DEMO-SERVICE');
        $repo = $this->get(ValueRepository::class);
        $defs = $this->get(AttributeDefinitionRepository::class);
        $this->seedInitialValues($repo, $productUid, $attr, $options, $farbeOption);
        $uid = fn(string $code) => $defs->get($code)->uid;

        $conn = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_product_value_int');
        try {
            $conn->transactional(function () use ($repo, $productUid): void {
                $repo->save($productUid, ['vt_jahr' => 1999]);
                throw new RuntimeException('outer abort');
            });
        } catch (RuntimeException) {
        }

        self::assertSame(2024, $repo->findForProduct($productUid)[$uid('vt_jahr')], 'outer rollback undoes nested save');
    }

    #[Test]
    public function bulkReadFindsProductsWithValues(): void
    {
        $attrs = $this->createTestAttributes();
        $attr = $attrs['attr'];
        $options = $attrs['options'];
        $farbeOption = $this->farbeOptionUid('Rot');
        $product1 = $this->productUid('DEMO-SERVICE');
        $product2 = $this->productUid('DEMO-SET-KURSE');
        $product3 = $this->productUid('DEMO-SET-START');
        $repo = $this->get(ValueRepository::class);
        $defs = $this->get(AttributeDefinitionRepository::class);
        $this->seedInitialValues($repo, $product1, $attr, $options, $farbeOption);
        $repo->save($product3, ['vt_jahr' => 7]);

        $bulk = $repo->findForProducts([$product1, $product3, $product2]);
        self::assertTrue(array_keys($bulk) == [$product1, $product3] || array_keys($bulk) == [$product3, $product1], 'bulk keys');
        self::assertSame([$defs->get('vt_jahr')->uid => 7], $bulk[$product3], 'bulk product 3');
    }

    #[Test]
    public function dataHandlerCopyAndDeleteValues(): void
    {
        $attrs = $this->createTestAttributes();
        $attr = $attrs['attr'];
        $options = $attrs['options'];
        $farbeOption = $this->farbeOptionUid('Rot');
        $productUid = $this->productUid('DEMO-SERVICE');
        $repo = $this->get(ValueRepository::class);
        $defs = $this->get(AttributeDefinitionRepository::class);
        $this->seedInitialValues($repo, $productUid, $attr, $options, $farbeOption);

        // set and remove translation to match the throwaway script's state before copying
        $repo->save($productUid, ['vt_material' => 'Polyamide'], 1);
        $repo->save($productUid, ['vt_material' => null], 1);

        $uid = fn(string $code) => $defs->get($code)->uid;

        $dh = $this->makeDataHandler([], ['tx_wscommerce_domain_model_product' => [$productUid => ['copy' => self::$demo['folder']]]]);
        $copy = (int)$dh->copyMappingArray_merged['tx_wscommerce_domain_model_product'][$productUid];

        // equal values (date values are separate DateTimeImmutable objects), order of the attributes does not matter
        $original = $repo->findForProduct($productUid);
        $copied = $repo->findForProduct($copy);
        ksort($original);
        ksort($copied);
        self::assertEquals($original, $copied, 'copy has values');
        self::assertSame('Polyamid', $repo->findForProduct($copy, 1)[$uid('vt_material')] ?? null, 'copy has translation');

        $repo->save($copy, ['vt_material' => 'Polyamide'], 1);
        self::assertSame('Polyamid', $repo->findForProduct($productUid, 1)[$uid('vt_material')], 'copy translation independent');

        $this->makeDataHandler([], ['tx_wscommerce_domain_model_product' => [$copy => ['delete' => 1]]]);
        self::assertTrue(count($repo->findForProduct($copy)) > 0, 'soft delete keeps values');

        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_product')
            ->delete('tx_wscommerce_domain_model_product', ['uid' => $copy]);
        self::assertTrue(array_sum($repo->removeOrphans(true)) > 0, 'cleanup dry-run finds orphan rows');
        $repo->removeOrphans();
        self::assertSame([], $repo->findForProduct($copy), 'cleanup removed them');
        self::assertSame(8, count($repo->findForProduct($productUid)), 'cleanup leaves product 1');
    }

    #[Test]
    public function dataHandlerHookRemovesValuesOnlyForDeletedRows(): void
    {
        $attrs = $this->createTestAttributes();
        $attr = $attrs['attr'];
        $options = $attrs['options'];
        $farbeOption = $this->farbeOptionUid('Rot');
        $product3 = $this->productUid('DEMO-SET-START');
        $repo = $this->get(ValueRepository::class);
        $defs = $this->get(AttributeDefinitionRepository::class);

        // product3 needs two values so the existing-product check sees both
        $repo->save($product3, ['vt_jahr' => 7]);
        $repo->save($product3, ['vt_gewicht' => 2]);

        $hook = GeneralUtility::makeInstance(DataHandlerValueHook::class);
        $dh = GeneralUtility::makeInstance(DataHandler::class);
        $dh->start([], []);

        $hook->processCmdmap_postProcess('delete', 'tx_wscommerce_domain_model_product', $product3, 1, $dh);
        self::assertSame(2, count($repo->findForProduct($product3)), 'hook: existing product keeps values');

        $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_product_value_int')->insert(
            'tx_wscommerce_product_value_int',
            ['product' => 999999, 'attribute' => $defs->get('vt_jahr')->uid, 'language' => 0, 'value' => 5]
        );
        $hook->processCmdmap_postProcess('delete', 'tx_wscommerce_domain_model_product', 999999, 1, $dh);
        self::assertSame([], $repo->findForProduct(999999), 'hook: hard-deleted product loses values');

        $repo->save($product3, ['vt_gewicht' => null]);
    }

    #[Test]
    public function attributeTypeChangeIgnoresOldTable(): void
    {
        $attrs = $this->createTestAttributes();
        $attr = $attrs['attr'];
        $options = $attrs['options'];
        $farbeOption = $this->farbeOptionUid('Rot');
        $productUid = $this->productUid('DEMO-SERVICE');
        $repo = $this->get(ValueRepository::class);
        $defs = $this->get(AttributeDefinitionRepository::class);
        $this->seedInitialValues($repo, $productUid, $attr, $options, $farbeOption);

        $conn = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_attribute');
        $conn->update('tx_wscommerce_domain_model_attribute', ['frontend_input' => 'decimal'], ['uid' => $defs->get('vt_jahr')->uid]);
        $defs->reset();
        self::assertSame(null, $repo->findForProduct($productUid)[$defs->get('vt_jahr')->uid] ?? null, 'changed type ignores old int row');

        $conn->update('tx_wscommerce_domain_model_attribute', ['frontend_input' => 'number'], ['uid' => $defs->get('vt_jahr')->uid]);
        $defs->reset();
    }

    #[Test]
    public function deleteOptionRemovesItFromValues(): void
    {
        $attrs = $this->createTestAttributes();
        $attr = $attrs['attr'];
        $options = $attrs['options'];
        $farbeOption = $this->farbeOptionUid('Rot');
        $productUid = $this->productUid('DEMO-SERVICE');
        $repo = $this->get(ValueRepository::class);
        $defs = $this->get(AttributeDefinitionRepository::class);
        $this->seedInitialValues($repo, $productUid, $attr, $options, $farbeOption);

        $repo->save($productUid, ['vt_farben' => [$options['Gelb'], $options['Gruen']]]);
        $repo->deleteForOption($options['Gruen']);
        self::assertSame([$options['Gelb']], $repo->findForProduct($productUid)[$defs->get('vt_farben')->uid], 'deleteForOption');
    }

    #[Test]
    public function removingAttributesAndOptionsCleansUpValues(): void
    {
        $attrs = $this->createTestAttributes();
        $attr = $attrs['attr'];
        $options = $attrs['options'];
        $farbeOption = $this->farbeOptionUid('Rot');
        $productUid = $this->productUid('DEMO-SERVICE');
        $product3 = $this->productUid('DEMO-SET-START');
        $repo = $this->get(ValueRepository::class);
        $defs = $this->get(AttributeDefinitionRepository::class);
        $this->seedInitialValues($repo, $productUid, $attr, $options, $farbeOption);
        $repo->save($product3, ['vt_gewicht' => 2]);

        $attrUids = array_map(fn($code) => $defs->get($code)->uid, ['vt_material', 'vt_beschreibung', 'vt_jahr', 'vt_gewicht', 'vt_eunorm', 'vt_pruefdatum', 'vt_farben']);
        $connAttr = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_attribute');
        $connAttr->executeStatement('DELETE FROM tx_wscommerce_domain_model_attribute WHERE uid IN (' . implode(',', $attrUids) . ')');
        $connOpt = $this->getConnectionPool()->getConnectionForTable('tx_wscommerce_domain_model_attributeoption');
        $connOpt->executeStatement("DELETE FROM tx_wscommerce_domain_model_attributeoption WHERE uid IN ({$options['Gelb']},{$options['Gruen']},{$options['Schwarz']})");
        $repo->removeOrphans();
        $defs->reset();
        $repo->save($productUid, ['farbe' => null]);

        self::assertSame([], $repo->findForProduct($productUid), 'product 1 clean again');
        self::assertSame([], $repo->findForProduct($product3), 'product 3 clean again');
    }
}